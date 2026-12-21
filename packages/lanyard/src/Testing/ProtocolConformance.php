<?php

namespace Lanyard\Testing;

use Firebase\JWT\JWT;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Assurance\AcrLevels;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Contracts\Assurance;
use Lanyard\Contracts\HostSessions;
use Lanyard\Contracts\People;
use Lanyard\Http\Interactions;
use Lanyard\Models\AccessToken;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\Models\SigningKey;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Signals\Effects;
use Lanyard\Signals\Senders;
use Lanyard\Signing\SigningKeys;
use Lanyard\Signing\Tokens;
use Lanyard\Subjects\Subjects;
use Lanyard\Support\Base64Url;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The OpenID Connect protocol end to end, through whichever host adapter
 * the test case supplies with its hooks: the code flow, userinfo, step-up,
 * prompt=none, every way a session ends, codes redeemed late or twice,
 * who may use an app, asking for it included, the minimum levels, the
 * claims an app maps to the host's user model, the groups claim, the
 * consent page, and an agent's tokens for an app's resource. A host whose
 * own frontend shows Lanyard's pages (lanyard.interactions.frontend) has
 * them read and answered through their handles, as that frontend does.
 * Route names only, so it runs wherever Lanyard's routes are, in a
 * Testbench case or a host app's own test case, with PHPUnit or Pest.
 *
 * For a test case extending Laravel's (Illuminate\Foundation\Testing\TestCase),
 * whose methods it calls. Test code that ships: it keeps the facades a test
 * uses, and gets the rest from the test's container. Laravel's TestCase is
 * named here only, not as a @mixin: Pint would import it, and the package
 * requires no laravel/framework.
 */
trait ProtocolConformance
{
    private Client $protocolApp;

    private Client $protocolOtherApp;

    private string $protocolVerifier;

    /** A person the host can sign in: a new one each call. */
    abstract protected function lanyardUser(): Authenticatable;

    /** Sign the person in to the host at this acr level, in this browser. */
    abstract protected function signInAt(Authenticatable $user, string $acr): void;

    /**
     * What the person does on the host's step-up page, to its strongest level; returns the authorize request's answer afterwards.
     *
     * @param  TestResponse<Response>  $challenge
     * @return TestResponse<Response>
     */
    abstract protected function answerStepUp(TestResponse $challenge): TestResponse;

    /** The host ends this browser's session its own way (signing out, an admin revoking it). */
    abstract protected function endHostSessionTheHostsWay(): void;

    /** The host moves this browser's session to a new handle. */
    abstract protected function moveHostSession(): void;

    /** This browser's session is over at the host, and nothing says so. */
    abstract protected function lapseHostSession(): void;

    protected function setUpProtocolConformance(): void
    {
        $this->app->make(SigningKeys::class)->rotate();

        Http::swap(new Factory);
        Http::fake(['*' => Http::response(status: 204)]);

        $this->protocolApp = $this->protocolRegister('app');
        $this->protocolOtherApp = $this->protocolRegister('other-app');
        $this->protocolVerifier = Str::random(64);
    }

    public function test_the_code_flow_gives_an_id_token_that_verifies_with_the_hosts_assurance(): void
    {
        $user = $this->lanyardUser();
        $level = $this->protocolLevels()->weakest();
        $this->signInAt($user, $level);

        $idToken = $this->protocolVerify($this->protocolExchange($this->protocolCode(['nonce' => 'the-nonce']))->assertOk()->json('id_token'));

        $this->assertSame('the-nonce', $idToken['nonce']);
        $this->assertSame($level, $idToken['acr']);
        $this->assertIsList($idToken['amr']);
        $this->assertNotEmpty($idToken['amr']);
        $this->assertEqualsWithDelta($this->app->make(ClockInterface::class)->now()->getTimestamp(), $idToken['auth_time'], 5);
        $this->assertNotEmpty($idToken['sid']);
        $this->assertSame($this->app->make(Subjects::class)->of($this->protocolApp, $user), $idToken['sub']);
    }

    public function test_userinfo_answers_the_same_subject_and_refuses_an_id_token(): void
    {
        $user = $this->lanyardUser();
        $this->signInAt($user, $this->protocolLevels()->weakest());
        $tokens = $this->protocolExchange($this->protocolCode())->json();

        $userinfo = $this->withToken($tokens['access_token'])->getJson($this->protocolRoute('lanyard.userinfo'))->assertOk();

        $this->assertSame($this->protocolVerify($tokens['id_token'])['sub'], $userinfo->json('sub'));
        $this->assertArrayHasKey('email', $userinfo->json());
        $this->withToken($tokens['id_token'])->getJson($this->protocolRoute('lanyard.userinfo'))->assertUnauthorized();
    }

    public function test_a_silent_guest_gets_login_required_with_the_issuer_and_state(): void
    {
        $query = $this->protocolRedirectQuery($this->get($this->protocolAuthorizeUrl(['prompt' => 'none'])));

        $this->assertSame('login_required', $query['error']);
        $this->assertSame($this->app->make(Tokens::class)->issuer(), $query['iss']);
        $this->assertSame('the-state', $query['state']);
    }

    public function test_acr_values_above_the_session_get_the_hosts_page_and_then_a_code_at_that_level(): void
    {
        $this->skipOnAOneLevelHost();

        $strongest = last($this->protocolLevels()->all());
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $url = $this->protocolAuthorizeUrl(['acr_values' => $strongest]);

        $challenge = $this->get($url);
        $this->assertNotRedirectedToTheApp($challenge);

        $code = $this->protocolRedirectQuery($this->answerStepUp($challenge))['code'];

        $this->assertSame($strongest, $this->protocolVerify($this->protocolExchange($code)->json('id_token'))['acr']);
    }

    /** OIDC Core 5.5.1.1: an essential acr that can't be met is a failed authentication, whatever the session's level. */
    public function test_an_essential_acr_the_host_doesnt_list_gets_access_denied(): void
    {
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $claims = ['id_token' => ['acr' => ['essential' => true, 'values' => ['urn:lanyard:test:no-such-level']]]];

        $response = $this->get($this->protocolAuthorizeUrl(['claims' => json_encode($claims, JSON_THROW_ON_ERROR)]));

        $this->assertStringStartsWith('https://app.example/callback?', (string) $response->headers->get('Location'));
        $query = $this->protocolRedirectQuery($response);
        $this->assertSame('access_denied', $query['error']);
        $this->assertSame('the-state', $query['state']);
        $this->assertArrayNotHasKey('code', $query);
    }

    public function test_max_age_past_the_last_verification_gets_the_hosts_page_and_then_a_fresh_auth_time(): void
    {
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $this->travel(2)->minutes();
        $url = $this->protocolAuthorizeUrl(['max_age' => '60']);

        $challenge = $this->get($url);
        $this->assertNotRedirectedToTheApp($challenge);

        $code = $this->protocolRedirectQuery($this->answerStepUp($challenge))['code'];

        $this->assertEqualsWithDelta($this->app->make(ClockInterface::class)->now()->getTimestamp(), $this->protocolVerify($this->protocolExchange($code)->json('id_token'))['auth_time'], 5);
    }

    public function test_prompt_login_asks_again_right_after_signing_in(): void
    {
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $this->travel(1)->seconds();

        $challenge = $this->get($this->protocolAuthorizeUrl(['prompt' => 'login']));
        $this->assertNotRedirectedToTheApp($challenge);

        $this->assertArrayHasKey('code', $this->protocolRedirectQuery($this->answerStepUp($challenge)));
    }

    public function test_prompt_none_that_needs_a_step_up_gets_login_required_and_shows_nothing(): void
    {
        $this->skipOnAOneLevelHost();

        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());

        $query = $this->protocolRedirectQuery($this->get($this->protocolAuthorizeUrl(['prompt' => 'none', 'acr_values' => last($this->protocolLevels()->all())])));

        $this->assertSame('login_required', $query['error']);
    }

    public function test_prompt_none_that_needs_a_step_up_leaves_nothing_to_come_back_to(): void
    {
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $this->travel(2)->minutes();

        $query = $this->protocolRedirectQuery($this->get($this->protocolAuthorizeUrl(['prompt' => 'none', 'max_age' => '60'])));

        $this->assertSame('login_required', $query['error']);
        $this->assertNull($this->app->make(SessionManager::class)->get('url.intended'));
    }

    public function test_the_hosts_own_sign_out_revokes_the_tokens_and_tells_each_app_once(): void
    {
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $signIns = [$this->protocolSignIn($this->protocolApp), $this->protocolSignIn($this->protocolOtherApp)];

        $this->endHostSessionTheHostsWay();

        $this->assertSessionEndedFor($signIns);
    }

    public function test_rp_initiated_logout_with_this_sessions_hint_signs_out_the_hosts_way(): void
    {
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $signIns = [$this->protocolSignIn($this->protocolApp), $this->protocolSignIn($this->protocolOtherApp)];

        $this->get($this->protocolRoute('lanyard.logout', [
            'id_token_hint' => $signIns[0]['id_token'],
            'post_logout_redirect_uri' => 'https://app.example/signed-out',
        ]))->assertRedirect('https://app.example/signed-out');

        $this->assertSessionEndedFor($signIns);
        $this->assertSignedOutOfTheHost();
    }

    public function test_rp_initiated_logout_without_a_hint_asks_and_the_answer_signs_out_the_hosts_way(): void
    {
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $signIns = [$this->protocolSignIn($this->protocolApp), $this->protocolSignIn($this->protocolOtherApp)];
        $logout = ['client_id' => $this->protocolApp->id, 'post_logout_redirect_uri' => 'https://app.example/signed-out'];

        $question = $this->get($this->protocolRoute('lanyard.logout', $logout));
        $this->assertAuthenticated($this->app->make(Repository::class)->get('lanyard.guard'));

        $this->assertSame('https://app.example/signed-out', $this->protocolSignOutAsked($question, $logout));

        $this->assertSessionEndedFor($signIns);
        $this->assertSignedOutOfTheHost();
    }

    public function test_a_moved_session_keeps_its_sid_and_its_end_still_reaches_every_app(): void
    {
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $before = $this->protocolSignIn($this->protocolApp);

        $this->moveHostSession();
        $signIns = [$this->protocolSignIn($this->protocolApp), $this->protocolSignIn($this->protocolOtherApp)];

        $this->assertSame($before['sid'], $signIns[0]['sid']);

        $this->endHostSessionTheHostsWay();

        $this->assertSessionEndedFor([$before, ...$signIns]);
    }

    public function test_the_sweep_ends_a_lapsed_session_and_leaves_a_live_one_alone(): void
    {
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $lapsed = $this->protocolSignIn($this->protocolApp);
        $this->lapseHostSession();

        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $live = $this->protocolSignIn($this->protocolApp);

        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertSessionEndedFor([$lapsed]);
        $this->withToken($live['access_token'])->getJson($this->protocolRoute('lanyard.userinfo'))->assertOk();
        $this->assertSame(0, $this->protocolLogoutTokens()->where('sid', $live['sid'])->count());
    }

    public function test_a_code_redeemed_after_its_session_ended_gets_invalid_grant_and_its_token_is_revoked(): void
    {
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $code = $this->protocolCode();

        $this->endHostSessionTheHostsWay();

        $this->protocolExchange($code)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->assertFalse(AccessToken::query()->where('revoked', false)->exists());
    }

    public function test_a_code_redeemed_twice_revokes_what_it_gave(): void
    {
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $code = $this->protocolCode();
        $accessToken = $this->protocolExchange($code)->assertOk()->json('access_token');

        $this->protocolExchange($code)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);

        $this->withToken($accessToken)->getJson($this->protocolRoute('lanyard.userinfo'))->assertUnauthorized();
    }

    public function test_an_unassigned_person_gets_the_no_access_page_and_no_code(): void
    {
        $this->protocolAdmitOnlyThoseAssigned();
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());

        $this->assertNoAccessPage($this->protocolAuthorizeUrl());
    }

    public function test_a_silent_request_from_an_unassigned_person_gets_access_denied_with_the_issuer_and_state(): void
    {
        $this->protocolAdmitOnlyThoseAssigned();
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());

        $response = $this->get($this->protocolAuthorizeUrl(['prompt' => 'none']));

        $this->assertStringStartsWith('https://app.example/callback?', (string) $response->headers->get('Location'));
        $this->assertAccessDenied($this->protocolRedirectQuery($response));
    }

    public function test_access_through_a_group_gives_a_code(): void
    {
        $user = $this->lanyardUser();
        $this->protocolAdmitOnlyThoseAssigned();
        $this->signInAt($user, $this->protocolLevels()->weakest());
        $this->assertNoAccessPage($this->protocolAuthorizeUrl());

        $this->protocolGiveAccessThroughAGroup($user);

        $idToken = $this->protocolVerify($this->protocolExchange($this->protocolCode())->assertOk()->json('id_token'));
        $this->assertSame($this->app->make(Subjects::class)->of($this->protocolApp, $user), $idToken['sub']);
    }

    public function test_access_removed_between_the_code_and_the_token_gets_invalid_grant_and_its_token_is_revoked(): void
    {
        $user = $this->lanyardUser();
        $this->protocolAdmitOnlyThoseAssigned();
        $this->protocolGiveAccessThroughAGroup($user);
        $this->signInAt($user, $this->protocolLevels()->weakest());
        $code = $this->protocolCode();

        $this->app->make(Members::class)->remove('protocol-staff', $this->protocolLogin($user), null);

        $this->protocolExchange($code)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->assertTrue(AccessToken::query()->where('revoked', true)->exists(), 'League stored the access token, and it is revoked.');
        $this->assertFalse(AccessToken::query()->where('revoked', false)->exists());
    }

    /**
     * The membership expires, and nothing has acted on that yet (the
     * sweep, which would revoke the token): userinfo asks for itself.
     */
    public function test_userinfo_refuses_a_token_whose_person_lost_access(): void
    {
        $user = $this->lanyardUser();
        $this->protocolAdmitOnlyThoseAssigned();
        $this->protocolGiveAccessThroughAGroup($user, '+10 minutes');
        $this->signInAt($user, $this->protocolLevels()->weakest());
        $signIn = $this->protocolSignIn($this->protocolApp);

        $this->travel(10)->minutes();

        $response = $this->withToken($signIn['access_token'])->getJson($this->protocolRoute('lanyard.userinfo'));

        $response->assertUnauthorized()->assertJson(['error' => 'invalid_token']);
        $this->assertStringContainsString('error="invalid_token"', (string) $response->headers->get('WWW-Authenticate'));
        $this->assertTrue(AccessToken::query()->where('revoked', false)->exists(), 'Nothing revoked the token: userinfo refused it.');
    }

    /**
     * Signed in to the app in two browsers and to the other app in one, the
     * person leaves the group that gave them the app: the app gets a logout
     * token for each IdP session, the other app nothing, and the host's
     * session goes on.
     */
    public function test_removing_access_signs_the_person_out_of_that_app_alone_and_keeps_their_session(): void
    {
        $user = $this->lanyardUser();
        $this->protocolAdmitOnlyThoseAssigned();
        $this->protocolGiveAccessThroughAGroup($user);
        $this->signInAt($user, $this->protocolLevels()->weakest());
        $elsewhere = $this->protocolSignIn($this->protocolApp);
        $this->signInAt($user, $this->protocolLevels()->weakest());
        $here = $this->protocolSignIn($this->protocolApp);
        $other = $this->protocolSignIn($this->protocolOtherApp);

        $this->app->make(Members::class)->remove('protocol-staff', $this->protocolLogin($user), null);

        $this->assertNotSame($elsewhere['sid'], $here['sid']);
        $this->assertEqualsCanonicalizing(
            [[$this->protocolApp->id, $elsewhere['sid']], [$this->protocolApp->id, $here['sid']]],
            $this->protocolLogoutTokens()->map(fn (array $token) => [$token['aud'], $token['sid']])->all(),
            'The app gets one logout token for each IdP session, the other app none.',
        );
        $this->withToken($elsewhere['access_token'])->getJson($this->protocolRoute('lanyard.userinfo'))->assertUnauthorized();
        $this->withToken($here['access_token'])->getJson($this->protocolRoute('lanyard.userinfo'))->assertUnauthorized();
        $this->withToken($other['access_token'])->getJson($this->protocolRoute('lanyard.userinfo'))->assertOk();

        $this->assertAuthenticated($this->app->make(Repository::class)->get('lanyard.guard'));
        $this->assertAccessDenied($this->protocolRedirectQuery($this->get($this->protocolAuthorizeUrl(['prompt' => 'none']))));
        $again = $this->protocolExchange($this->protocolCode(['prompt' => 'none'], $this->protocolOtherApp), $this->protocolOtherApp)->assertOk();
        $this->assertSame($other['sid'], $this->protocolVerify($again->json('id_token'), $this->protocolOtherApp)['sid'], 'The same IdP session signs in to the other app again.');
    }

    /**
     * The membership that gives the person the app expires: the sweep signs
     * them out of the app alone, once however often it runs, and the host's
     * session goes on.
     */
    public function test_access_that_expires_signs_the_person_out_of_that_app_alone_at_the_sweep_and_keeps_their_session(): void
    {
        $user = $this->lanyardUser();
        $this->protocolAdmitOnlyThoseAssigned();
        $this->protocolGiveAccessThroughAGroup($user, '+1 minute');
        $this->signInAt($user, $this->protocolLevels()->weakest());
        $here = $this->protocolSignIn($this->protocolApp);
        $other = $this->protocolSignIn($this->protocolOtherApp);

        $this->travel(1)->minutes();
        $this->assertSame([0, 0], [Artisan::call('lanyard:sweep'), Artisan::call('lanyard:sweep')], 'The sweep, run twice.');

        $this->assertSame(
            [[$this->protocolApp->id, $here['sid']]],
            $this->protocolLogoutTokens()->map(fn (array $token) => [$token['aud'], $token['sid']])->all(),
            'The app gets one logout token, the other app none.',
        );
        $this->withToken($here['access_token'])->getJson($this->protocolRoute('lanyard.userinfo'))->assertUnauthorized();
        $this->withToken($other['access_token'])->getJson($this->protocolRoute('lanyard.userinfo'))->assertOk();
        $this->assertTrue(AccessToken::query()->where('client_id', $this->protocolApp->id)->sole()->revoked, 'The sweep revoked the app\'s token.');
        $this->assertAuthenticated($this->app->make(Repository::class)->get('lanyard.guard'));
        $again = $this->protocolExchange($this->protocolCode(['prompt' => 'none'], $this->protocolOtherApp), $this->protocolOtherApp)->assertOk();
        $this->assertSame($other['sid'], $this->protocolVerify($again->json('id_token'), $this->protocolOtherApp)['sid'], 'The same IdP session signs in to the other app again.');
    }

    /** Nobody is asked to prove more for an app they may not use. */
    public function test_an_unassigned_person_short_of_the_requirement_gets_the_no_access_page_not_a_sign_in_or_step_up(): void
    {
        $this->protocolAdmitOnlyThoseAssigned();
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $this->travel(1)->seconds();

        $this->assertNoAccessPage($this->protocolAuthorizeUrl(['prompt' => 'login']));
    }

    /**
     * The person asks on the page, as the page's form sends it, and comes
     * back to the page, which no longer offers the form: nothing until an
     * approver says yes through the API, and then a code.
     */
    public function test_a_requestable_apps_page_offers_the_form_and_once_approved_the_person_gets_a_code(): void
    {
        $user = $this->lanyardUser();
        $approver = $this->lanyardUser();
        $this->protocolAdmitOnlyThoseAssigned();
        $this->app->make(AccessRequests::class)->setRequestable($this->protocolApp, true, null);
        $this->signInAt($user, $this->protocolLevels()->weakest());
        $page = $this->assertNoAccessPage($this->protocolAuthorizeUrl());
        $this->assertTrue($this->protocolOffersToAsk($page), 'The page offers the form to ask for access.');

        $back = $this->protocolAskForAccess($page, 'For the quarterly report');

        $this->assertSame($this->protocolRoute('lanyard.authorize'), strtok($back, '?'), 'Back to the authorize request.');
        parse_str((string) parse_url($this->protocolAuthorizeUrl(), PHP_URL_QUERY), $asked);
        parse_str((string) parse_url($back, PHP_URL_QUERY), $query);
        $this->assertEquals($asked, $query, 'The very request the page came from.');
        $again = $this->assertNoAccessPage($back);
        $this->assertFalse($this->protocolOffersToAsk($again), 'Asked once, the page offers the form no more.');

        $pending = $this->app->make(AccessRequests::class)->listPending()->sole();
        $this->assertSame([(string) $user->getAuthIdentifier(), $this->protocolApp->id, 'For the quarterly report'], [$pending->user_id, $pending->client_id, $pending->reason]);
        $this->app->make(AccessRequests::class)->approve($pending->id, (string) $approver->getAuthIdentifier(), null);

        $idToken = $this->protocolVerify($this->protocolExchange($this->protocolCode())->assertOk()->json('id_token'));
        $this->assertSame($this->app->make(Subjects::class)->of($this->protocolApp, $user), $idToken['sub']);
    }

    /**
     * A client's minimum level above the session gets the host's step-up
     * whatever the app asks: nothing, a weaker level, or a weaker level as
     * essential. The ID token's acr answers what was asked (OIDC Core
     * 5.5.1.1): the session's level, or for an essential acr the value
     * asked for that the session meets.
     */
    public function test_a_client_minimum_above_the_session_gets_the_hosts_page_whatever_the_app_asks(): void
    {
        $this->skipOnAOneLevelHost();

        $weakest = $this->protocolLevels()->weakest();
        $strongest = last($this->protocolLevels()->all());
        $this->app->make(Clients::class)->setMinimumAcr($this->protocolApp, $strongest, null);
        $essential = json_encode(['id_token' => ['acr' => ['essential' => true, 'values' => [$weakest]]]], JSON_THROW_ON_ERROR);

        foreach ([
            'nothing' => [[], $strongest],
            'a weaker level' => [['acr_values' => $weakest], $strongest],
            'a weaker level as essential' => [['claims' => $essential], $weakest],
        ] as $asked => [$parameters, $acr]) {
            $this->signInAt($this->lanyardUser(), $weakest);
            $challenge = $this->get($this->protocolAuthorizeUrl($parameters));
            $this->assertNotRedirectedToTheApp($challenge);

            $code = $this->protocolRedirectQuery($this->answerStepUp($challenge))['code'];

            $this->assertSame($acr, $this->protocolVerify($this->protocolExchange($code)->json('id_token'))['acr'], "The app asking for {$asked}.");
        }
    }

    /** A group's minimum level holds its members, and nobody else, on every app: this one admits everyone. */
    public function test_a_group_minimum_above_the_session_gets_its_members_the_hosts_page_at_any_app(): void
    {
        $this->skipOnAOneLevelHost();

        $weakest = $this->protocolLevels()->weakest();
        $strongest = last($this->protocolLevels()->all());
        $member = $this->lanyardUser();
        $this->app->make(Groups::class)->create('protocol-strict', null, null);
        $this->app->make(Groups::class)->setMinimumAcr('protocol-strict', $strongest, null);
        $this->app->make(Members::class)->add('protocol-strict', $this->protocolLogin($member), null, null);

        $this->signInAt($this->lanyardUser(), $weakest);
        $this->assertSame($weakest, $this->protocolVerify($this->protocolExchange($this->protocolCode())->json('id_token'))['acr'], 'Someone outside the group signs in at their level.');

        $this->signInAt($member, $weakest);
        $challenge = $this->get($this->protocolAuthorizeUrl());
        $this->assertNotRedirectedToTheApp($challenge);
        $code = $this->protocolRedirectQuery($this->answerStepUp($challenge))['code'];

        $this->assertSame($strongest, $this->protocolVerify($this->protocolExchange($code)->json('id_token'))['acr']);
    }

    /** A minimum level the host doesn't declare could never be met, and is never lowered: it can't be set at all. */
    public function test_a_minimum_the_host_doesnt_declare_is_refused_naming_the_level_and_the_hosts_levels(): void
    {
        $level = 'urn:lanyard:test:no-such-level';
        $refusal = 'A minimum level (min_acr) is one of the levels this provider declares ('.implode(', ', $this->protocolLevels()->all()).'), not "'.$level.'".';
        $groups = $this->app->make(Groups::class);
        $groups->create('protocol-strict', null, null);

        foreach ([
            'registering a client' => fn () => $this->app->make(Clients::class)->register($this->app->make(ClientRegistrations::class)->make(name: 'strict-app', redirectUris: ['https://strict-app.example/callback'], minAcr: $level)),
            'setting a client\'s' => fn () => $this->app->make(Clients::class)->setMinimumAcr($this->protocolApp, $level, null),
            'setting a group\'s' => fn () => $groups->setMinimumAcr('protocol-strict', $level, null),
        ] as $what => $set) {
            try {
                $set();
                $this->fail("{$what}: a minimum the host doesn't declare was taken.");
            } catch (ValidationException $exception) {
                $this->assertSame(['min_acr' => [$refusal]], $exception->errors(), $what);
            }
        }

        $this->assertFalse(Client::query()->where('name', 'strict-app')->exists());
        $this->assertNull($this->protocolApp->refresh()->min_acr);
        $this->assertNull($groups->named('protocol-strict')->min_acr);
    }

    /**
     * A minimum the host doesn't declare that no setter checked (the
     * provider's, from config) or that the host's levels no longer hold (a
     * client's, stored before they changed) is never lowered to one the host
     * has: the sign in gets access_denied, silent or not, however strong the
     * session.
     */
    public function test_a_minimum_the_host_doesnt_declare_answers_a_sign_in_with_access_denied(): void
    {
        $level = 'urn:lanyard:test:no-such-level';
        $config = $this->app->make(Repository::class);
        $this->signInAt($this->lanyardUser(), last($this->protocolLevels()->all()));

        $config->set('lanyard.minimum_acr', $level);
        $this->assertMinimumRefused($this->get($this->protocolAuthorizeUrl()), 'The provider\'s minimum level (lanyard.minimum_acr) is one it doesn\'t offer: an operator has to correct it.');

        $config->set('lanyard.minimum_acr', null);
        $this->protocolApp->forceFill(['min_acr' => $level])->save();
        $this->assertMinimumRefused($this->get($this->protocolAuthorizeUrl(['prompt' => 'none'])), "Signing in to this app needs at least {$level}, which this provider no longer offers.");
    }

    /**
     * A claim the app maps to a path on the host's user model is read from the
     * person the host's People found: in the ID token when the app asks for it
     * there, and from userinfo with the profile scope.
     */
    public function test_the_id_token_carries_a_claim_the_app_maps_to_the_hosts_user_model(): void
    {
        $user = $this->lanyardUser();
        $email = (string) data_get($user, 'email');
        $this->app->make(Clients::class)->mapClaims($this->protocolApp, ['work_email' => 'email'], null);
        $this->signInAt($user, $this->protocolLevels()->weakest());

        $tokens = $this->protocolExchange($this->protocolCode(['claims' => json_encode(['id_token' => ['work_email' => null]], JSON_THROW_ON_ERROR)]))->assertOk()->json();

        $this->assertSame($email, $this->protocolVerify($tokens['id_token'])['work_email'] ?? null);
        $this->withToken($tokens['access_token'])->getJson($this->protocolRoute('lanyard.userinfo'))->assertOk()->assertJsonPath('work_email', $email);
    }

    public function test_discovery_lists_the_groups_scope_and_claim(): void
    {
        $discovery = $this->getJson($this->protocolRoute('lanyard.discovery'))->assertOk();

        $this->assertContains('groups', $discovery->json('scopes_supported'));
        $this->assertContains('groups', $discovery->json('claims_supported'));
    }

    public function test_with_the_groups_scope_userinfo_lists_the_persons_groups_the_app_may_see(): void
    {
        $user = $this->lanyardUser();
        $app = $this->app->make(Clients::class)->register($this->app->make(ClientRegistrations::class)->make(
            name: 'grouped-app',
            redirectUris: ['https://grouped-app.example/callback'],
            scopes: ['openid', 'groups'],
            secret: $this->protocolSecretFor('grouped-app'),
            access: ClientAccess::Assigned,
        ));

        foreach (['protocol-staff', 'protocol-other'] as $group) {
            $this->app->make(Groups::class)->create($group, null, null);
            $this->app->make(Members::class)->add($group, $this->protocolLogin($user), null, null);
        }

        $this->app->make(Assignments::class)->assignGroup($app, 'protocol-staff', null, null);
        $this->signInAt($user, $this->protocolLevels()->weakest());

        $tokens = $this->protocolExchange($this->protocolCode(['scope' => 'openid groups'], $app), $app)->assertOk()->json();

        $this->withToken($tokens['access_token'])->getJson($this->protocolRoute('lanyard.userinfo'))->assertOk()->assertJsonPath('groups', ['protocol-staff']);
    }

    // Agents: consent.

    /**
     * A third-party app gets the host's consent page, in whatever look the
     * host gives it, and no code; approving through the page's own form
     * gives one, and remembers it, so the next sign in asks nothing.
     */
    public function test_a_third_party_app_gets_the_consent_page_and_once_approved_a_code(): void
    {
        $this->app->make(Clients::class)->setFirstParty($this->protocolApp, false);
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());

        $code = $this->protocolApprove($this->get($this->protocolAuthorizeUrl()));

        $this->protocolExchange($code)->assertOk();
        $this->assertArrayHasKey('code', $this->protocolRedirectQuery($this->get($this->protocolAuthorizeUrl())), 'Remembered.');
    }

    /**
     * A public client sending the code to this device can't prove it is the
     * client it names (RFC 8252 section 8.6): remembered consent still
     * shows the page, and a silent request gets consent_required.
     */
    public function test_a_public_app_on_this_device_gets_the_consent_page_with_consent_remembered(): void
    {
        $local = $this->protocolRegister('local-app');
        $local->forceFill(['secret' => null, 'redirect_uris' => ['http://127.0.0.1/callback']])->save();
        $this->app->make(Clients::class)->setFirstParty($local, false);
        $atPort = ['redirect_uri' => 'http://127.0.0.1:43110/callback'];
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $this->protocolApprove($this->get($this->protocolAuthorizeUrl($atPort, $local)));

        $this->protocolApprove($this->get($this->protocolAuthorizeUrl($atPort, $local)));

        $silent = $this->get($this->protocolAuthorizeUrl([...$atPort, 'prompt' => 'none'], $local));
        $this->assertStringStartsWith('http://127.0.0.1:43110/callback?', (string) $silent->headers->get('Location'));
        $this->assertSame('consent_required', $this->protocolRedirectQuery($silent)['error'] ?? null);
    }

    /**
     * Signed in to the app: its tokens, and the claims of its ID token.
     *
     * @return array{access_token: string, id_token: string, sid: string, client: Client}
     */
    private function protocolSignIn(Client $client): array
    {
        $tokens = $this->protocolExchange($this->protocolCode(client: $client), $client)->assertOk()->json();
        $this->withToken($tokens['access_token'])->getJson($this->protocolRoute('lanyard.userinfo'))->assertOk();

        return [
            'access_token' => $tokens['access_token'],
            'id_token' => $tokens['id_token'],
            'sid' => $this->protocolVerify($tokens['id_token'], $client)['sid'],
            'client' => $client,
        ];
    }

    /** @param  list<array{access_token: string, id_token: string, sid: string, client: Client}>  $signIns */
    private function assertSessionEndedFor(array $signIns): void
    {
        foreach ($signIns as $signIn) {
            $this->withToken($signIn['access_token'])->getJson($this->protocolRoute('lanyard.userinfo'))->assertUnauthorized();
        }

        $expected = collect($signIns)->map(fn (array $signIn) => [$signIn['client']->id, $signIn['sid']])->unique()->sort()->values()->all();
        $sent = $this->protocolLogoutTokens()
            ->filter(fn (array $token) => in_array($token['sid'], array_column($signIns, 'sid'), true))
            ->map(fn (array $token) => [$token['aud'], $token['sid']])->sort()->values()->all();

        $this->assertSame($expected, $sent, 'Each app gets exactly one logout token, with its sid.');
    }

    /** Signed out the host's way, not only out of Lanyard: the next silent sign in finds nobody. */
    private function assertSignedOutOfTheHost(): void
    {
        $this->assertGuest($this->app->make(Repository::class)->get('lanyard.guard'));
        $this->assertSame('login_required', $this->protocolRedirectQuery($this->get($this->protocolAuthorizeUrl(['prompt' => 'none'])))['error']);
    }

    /** @return Collection<int, array{aud: string, sid: string}> the logout tokens sent so far, verified */
    private function protocolLogoutTokens(): Collection
    {
        return collect(Http::recorded())
            ->map(fn (array $exchange) => $exchange[0])
            ->filter(fn (SentRequest $request) => str_ends_with($request->url(), '/backchannel'))
            ->map(function (SentRequest $request) {
                $client = collect([$this->protocolApp, $this->protocolOtherApp])->firstOrFail(fn (Client $client) => $client->backchannel_logout_uri === $request->url());
                $claims = $this->protocolVerify($request['logout_token'], $client);

                $this->assertArrayHasKey(Tokens::BACKCHANNEL_LOGOUT_EVENT, $claims['events']);

                return ['aud' => $client->id, 'sid' => (string) $claims['sid']];
            })
            ->values();
    }

    /**
     * The host's no-access page for this authorize request, in whatever look
     * the host gives it: the app's name, and a way back to the app with
     * access_denied. No code was issued. A frontend of the host's own gives
     * the way back only as the answer to leave, which uses its handle up, so
     * the page returned is the authorize request's again, still unanswered.
     *
     * @return TestResponse<Response> the page
     */
    private function assertNoAccessPage(string $authorizeUrl): TestResponse
    {
        $response = $this->get($authorizeUrl);

        if ($this->protocolHeadless()) {
            $handle = $this->protocolHandle($response, Interactions::NO_ACCESS, 403);
            $this->protocolInteraction(Interactions::NO_ACCESS, $handle)->assertJsonPath('client.name', $this->protocolApp->name);
            $this->assertFalse(AuthCode::query()->exists(), 'No code was issued.');
            $back = $this->protocolDecide(Interactions::NO_ACCESS, $handle, ['decision' => 'leave']);
            $this->assertStringStartsWith('https://app.example/callback?', $back, 'The way back is to the app\'s redirect URI.');
            parse_str((string) parse_url($back, PHP_URL_QUERY), $query);

            /** @var array<string, string> $query */
            $this->assertAccessDenied($query);

            return $this->get($authorizeUrl);
        }

        $response->assertForbidden()->assertSeeText('Back to '.$this->protocolApp->name);
        $this->assertFalse(AuthCode::query()->exists(), 'No code was issued.');

        if (preg_match('/href="(https:\/\/app\.example\/callback\?[^"]*)"/', (string) $response->getContent(), $link) !== 1) {
            $this->fail('The page links back to the app\'s redirect URI.');
        }

        parse_str((string) parse_url(html_entity_decode($link[1], ENT_QUOTES | ENT_HTML5), PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        $this->assertAccessDenied($query);

        return $response;
    }

    /**
     * Whether the host's no-access page offers to ask for access: its form,
     * or for a frontend of the host's own, the page's data saying so.
     *
     * @param  TestResponse<Response>  $page
     */
    private function protocolOffersToAsk(TestResponse $page): bool
    {
        if (! $this->protocolHeadless()) {
            return $this->protocolAccessRequestForm($page) !== [];
        }

        $shown = $this->protocolInteraction(Interactions::NO_ACCESS, $this->protocolHandle($page, Interactions::NO_ACCESS, 403))->json();

        return $shown['requestable'] === true && $shown['pending'] === false;
    }

    /**
     * The person asks for access on the host's no-access page, as its form
     * (or a frontend of the host's own) sends it: where the browser goes next.
     *
     * @param  TestResponse<Response>  $page
     */
    private function protocolAskForAccess(TestResponse $page, string $reason): string
    {
        if ($this->protocolHeadless()) {
            return $this->protocolDecide(Interactions::NO_ACCESS, $this->protocolHandle($page, Interactions::NO_ACCESS, 403), ['reason' => $reason]);
        }

        $back = $this->post($this->protocolRoute('lanyard.access-requests'), [...$this->protocolAccessRequestForm($page), 'reason' => $reason]);

        return (string) $back->assertStatus(303)->assertRedirect()->headers->get('Location');
    }

    /**
     * The host's logout question, shown, answered yes as its form (or a
     * frontend of the host's own) sends it: where the browser goes next.
     *
     * @param  TestResponse<Response>  $question
     * @param  array<string, string>  $logout  the logout request's parameters
     */
    private function protocolSignOutAsked(TestResponse $question, array $logout): string
    {
        if ($this->protocolHeadless()) {
            return $this->protocolDecide(Interactions::LOGOUT, $this->protocolHandle($question, Interactions::LOGOUT, 200));
        }

        $question->assertOk();

        return (string) $this->post($this->protocolRoute('lanyard.logout.confirm'), $logout)->assertRedirect()->headers->get('Location');
    }

    /**
     * What the host's no-access page's form to ask for access sends, its
     * hidden fields (the CSRF token, the authorize request's parameters),
     * found by where it posts; none without that form.
     *
     * @param  TestResponse<Response>  $page
     * @return array<string, string>
     */
    private function protocolAccessRequestForm(TestResponse $page): array
    {
        return $this->protocolForm($page, 'lanyard.access-requests');
    }

    /**
     * The hidden fields of the page's form that posts to this route; none
     * without one.
     *
     * @param  TestResponse<Response>  $page
     * @return array<string, string>
     */
    private function protocolForm(TestResponse $page, string $route): array
    {
        preg_match_all('/<form\b([^>]*)>(.*?)<\/form>/s', (string) $page->getContent(), $forms, PREG_SET_ORDER);

        foreach ($forms as [, $form, $body]) {
            if (($this->protocolAttributes($form)['action'] ?? null) !== $this->protocolRoute($route)) {
                continue;
            }

            preg_match_all('/<input\b([^>]*)>/', $body, $inputs);
            $fields = [];

            foreach (array_map($this->protocolAttributes(...), $inputs[1]) as $input) {
                if (($input['type'] ?? null) === 'hidden' && isset($input['name'])) {
                    $fields[$input['name']] = $input['value'] ?? '';
                }
            }

            return $fields;
        }

        return [];
    }

    /**
     * The host's consent page: shown (200, so no code went back), with a form
     * posting to the consent route, which the person answers with decision=approve,
     * or on a frontend of the host's own, answered with allow.
     * Returns the code the authorize request then gives.
     *
     * @param  TestResponse<Response>  $page
     */
    private function protocolApprove(TestResponse $page): string
    {
        $back = $this->protocolHeadless()
            ? $this->protocolDecide(Interactions::CONSENT, $this->protocolHandle($page, Interactions::CONSENT, 200), ['decision' => 'allow'])
            : $this->protocolApproveThroughTheForm($page);
        $query = $this->protocolRedirectQuery($this->get($back));
        $this->assertArrayHasKey('code', $query, 'Approved, the authorize request answers with a code: '.json_encode($query));

        return $query['code'];
    }

    /**
     * @param  TestResponse<Response>  $page
     * @return string where the consent page's form sends the browser
     */
    private function protocolApproveThroughTheForm(TestResponse $page): string
    {
        $form = $this->protocolForm($page->assertOk(), 'lanyard.consent');
        $this->assertNotSame([], $form, 'The consent page, not a code, offers its form.');

        return (string) $this->post($this->protocolRoute('lanyard.consent'), [...$form, 'decision' => 'approve'])->assertStatus(303)->headers->get('Location');
    }

    /** Whether the host shows Lanyard's pages on a frontend of its own (lanyard.interactions.frontend). */
    private function protocolHeadless(): bool
    {
        return $this->app->make(Repository::class)->get('lanyard.interactions.frontend') !== null;
    }

    /**
     * The handle a response sent the browser to the host's frontend with,
     * for its page of this kind, which reads with the status Lanyard's own
     * page would have answered.
     *
     * @param  TestResponse<Response>  $response
     */
    private function protocolHandle(TestResponse $response, string $kind, int $status): string
    {
        $location = (string) $response->assertStatus(303)->headers->get('Location');
        $this->assertStringContainsString("/{$kind}?handle=", $location, "The {$kind} page, on the host's frontend.");
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $handle = $query['handle'] ?? null;
        $this->assertIsString($handle, 'One handle.');
        $this->protocolInteraction($kind, $handle)->assertJsonPath('status', $status);

        return $handle;
    }

    /** @return TestResponse<Response> the page behind a handle, as the host's frontend reads it */
    private function protocolInteraction(string $kind, string $handle): TestResponse
    {
        return $this->getJson($this->protocolRoute('lanyard.interactions.show', ['kind' => $kind, 'handle' => $handle]))->assertOk()->assertJsonPath('kind', $kind);
    }

    /**
     * The person's answer to the page behind a handle, as the host's frontend sends it.
     *
     * @param  array<string, string>  $answer
     * @return string where the browser goes next
     */
    private function protocolDecide(string $kind, string $handle, array $answer = []): string
    {
        return (string) $this->postJson($this->protocolRoute('lanyard.interactions.decide', ['kind' => $kind, 'handle' => $handle]), $answer)->assertOk()->json('redirect');
    }

    /** @return array<string, string> an HTML tag's quoted attributes, decoded */
    private function protocolAttributes(string $tag): array
    {
        preg_match_all('/([a-z_-]+)="([^"]*)"/', $tag, $attributes);

        return array_map(fn (string $value) => html_entity_decode($value, ENT_QUOTES | ENT_HTML5), array_combine($attributes[1], $attributes[2]));
    }

    /** @param  array<string, string>  $query  what the client's redirect URI is given */
    private function assertAccessDenied(array $query): void
    {
        $this->assertSame('access_denied', $query['error'] ?? null);
        $this->assertSame('the-state', $query['state'] ?? null);
        $this->assertSame($this->app->make(Tokens::class)->issuer(), $query['iss'] ?? null);
        $this->assertArrayNotHasKey('code', $query);
    }

    /**
     * A minimum the host doesn't declare, answered: access_denied back at the
     * app, with the reason, and no code.
     *
     * @param  TestResponse<Response>  $response
     */
    private function assertMinimumRefused(TestResponse $response, string $description): void
    {
        $this->assertStringStartsWith('https://app.example/callback?', (string) $response->headers->get('Location'));
        $query = $this->protocolRedirectQuery($response);

        $this->assertAccessDenied($query);
        $this->assertSame($description, $query['error_description'] ?? null);
        $this->assertFalse(AuthCode::query()->exists(), 'No code was issued.');
    }

    /** @param  TestResponse<Response>  $response */
    private function assertNotRedirectedToTheApp(TestResponse $response): void
    {
        $this->assertStringStartsNotWith('https://app.example/', (string) $response->headers->get('Location'), 'The host shows its own page first.');
    }

    /** @param  array<string, string>  $parameters */
    private function protocolCode(array $parameters = [], ?Client $client = null): string
    {
        $query = $this->protocolRedirectQuery($this->get($this->protocolAuthorizeUrl($parameters, $client)));

        $this->assertArrayHasKey('code', $query, 'The authorize request answers with a code: '.json_encode($query));

        return $query['code'];
    }

    /** @param  array<string, mixed>  $parameters */
    private function protocolAuthorizeUrl(array $parameters = [], ?Client $client = null): string
    {
        $client ??= $this->protocolApp;

        return $this->protocolRoute('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid email profile',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', $this->protocolVerifier, true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ]);
    }

    /** @return TestResponse<Response> */
    private function protocolExchange(string $code, ?Client $client = null): TestResponse
    {
        $client ??= $this->protocolApp;

        return $this->post($this->protocolRoute('lanyard.token'), [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $client->redirect_uris[0],
            'client_id' => $client->id,
            'client_secret' => $this->protocolSecret($client),
            'code_verifier' => $this->protocolVerifier,
        ]);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, string>
     */
    private function protocolRedirectQuery(TestResponse $response): array
    {
        $response->assertRedirect();
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }

    /**
     * @param  non-empty-string  $jwt
     * @return array<string, mixed> the claims of a token signed with a key the JWKS publishes, for this client
     */
    private function protocolVerify(string $jwt, ?Client $client = null): array
    {
        $token = (new Parser(new JoseEncoder))->parse($jwt);
        $this->assertInstanceOf(UnencryptedToken::class, $token);

        $key = SigningKey::query()->findOrFail((string) $token->headers()->get('kid'));
        $this->assertContains($key->jwk(), $this->get($this->protocolRoute('lanyard.jwks'))->json('keys'));

        $this->assertTrue((new Validator)->validate(
            $token,
            new SignedWith(new Sha256, InMemory::plainText($key->public_key)),
            new IssuedBy($this->app->make(Tokens::class)->issuer()),
            new PermittedFor(($client ?? $this->protocolApp)->id),
        ), 'The token is signed with a published key, by this issuer, for this client.');

        return $token->claims()->all();
    }

    /**
     * A host with one level has none above the session to ask for: every
     * session meets it. test_prompt_none_that_needs_a_step_up_leaves_nothing_to_come_back_to
     * still asks such a host for a silent step-up, through max_age.
     */
    private function skipOnAOneLevelHost(): void
    {
        if (count($this->protocolLevels()->all()) === 1) {
            $this->markTestSkipped('The host has one level, which every session meets, so there is no level above the session to ask for.');
        }
    }

    private function protocolLevels(): AcrLevels
    {
        return AcrLevels::of($this->app->make(Assurance::class));
    }

    /** The app stops admitting everyone: only those assigned to it. */
    private function protocolAdmitOnlyThoseAssigned(): void
    {
        $this->app->make(Assignments::class)->setAccess($this->protocolApp, ClientAccess::Assigned, null);
    }

    private function protocolGiveAccessThroughAGroup(Authenticatable $user, ?string $expires = null): void
    {
        $this->app->make(Groups::class)->create('protocol-staff', null, null);
        $this->app->make(Members::class)->add('protocol-staff', $this->protocolLogin($user), $expires, null);
        $this->app->make(Assignments::class)->assignGroup($this->protocolApp, 'protocol-staff', null, null);
    }

    /**
     * What the person signs in with, as the governance API names people
     * (People::findByLogin()): their email address, on every host this
     * suite runs on.
     */
    private function protocolLogin(Authenticatable $user): string
    {
        $login = (string) data_get($user, 'email');

        $this->assertSame($user->getAuthIdentifier(), $this->app->make(People::class)->findByLogin($login)?->getAuthIdentifier(), 'The host finds people by their email address.');

        return $login;
    }

    private function protocolRegister(string $name): Client
    {
        return $this->app->make(Clients::class)->register($this->app->make(ClientRegistrations::class)->make(
            name: $name,
            redirectUris: ["https://{$name}.example/callback"],
            postLogoutRedirectUris: ["https://{$name}.example/signed-out"],
            backchannelLogoutUri: "https://{$name}.example/backchannel",
            secret: $this->protocolSecretFor($name),
            access: ClientAccess::Everyone,
        ));
    }

    /** @param  array<string, mixed>  $parameters */
    private function protocolRoute(string $name, array $parameters = []): string
    {
        return $this->app->make(UrlGenerator::class)->route($name, $parameters);
    }

    private function protocolSecret(Client $client): string
    {
        return $this->protocolSecretFor($client->name);
    }

    private function protocolSecretFor(string $name): string
    {
        return str_pad($name.'-secret', 48, '-');
    }

    // Refresh tokens.

    public function test_a_replayed_refresh_token_revokes_its_chain(): void
    {
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $first = $this->protocolRefreshableSignIn();
        $rotated = $this->protocolRefresh($first['refresh_token'])->assertOk()->json();

        $this->protocolRefresh($first['refresh_token'])->assertStatus(400)->assertJson(['error' => 'invalid_grant']);

        $this->protocolRefresh($rotated['refresh_token'])->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->withToken($rotated['access_token'])->getJson($this->protocolRoute('lanyard.userinfo'))->assertUnauthorized();
    }

    public function test_an_ended_session_revokes_its_refresh_tokens(): void
    {
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $rotated = $this->protocolRefresh($this->protocolRefreshableSignIn()['refresh_token'])->assertOk()->json();

        $this->endHostSessionTheHostsWay();

        $this->protocolRefresh($rotated['refresh_token'])->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists());
    }

    /** @return array{access_token: string, refresh_token: string} what the app gets, once it's registered for refresh tokens */
    private function protocolRefreshableSignIn(): array
    {
        $this->app->make(Clients::class)->setRefreshTokens($this->protocolApp, true);
        $tokens = $this->protocolExchange($this->protocolCode())->assertOk()->json();
        $this->assertArrayHasKey('refresh_token', $tokens);

        return $tokens;
    }

    /** @return TestResponse<Response> */
    private function protocolRefresh(string $refreshToken, ?Client $client = null): TestResponse
    {
        $client ??= $this->protocolApp;

        return $this->post($this->protocolRoute('lanyard.token'), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $client->id,
            'client_secret' => $this->protocolSecret($client),
        ]);
    }

    // Signing a person out everywhere.

    public function test_signing_out_everywhere_ends_each_of_the_persons_sessions_and_tells_each_app_once(): void
    {
        $person = $this->lanyardUser();
        $this->signInAt($person, $this->protocolLevels()->weakest());
        $elsewhere = $this->protocolSignIn($this->protocolApp);

        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $someoneElse = $this->protocolSignIn($this->protocolApp);

        $this->signInAt($person, $this->protocolLevels()->weakest());
        $here = [$this->protocolSignIn($this->protocolApp), $this->protocolSignIn($this->protocolOtherApp)];

        $this->app->make(HostSessions::class)->signOutEverywhere((string) $person->getAuthIdentifier());

        $this->assertSessionEndedFor([$elsewhere, ...$here]);
        // This browser's next request signs it out (Keyring sends it on to the same URL), and then a silent sign in finds nobody.
        $this->get($this->protocolAuthorizeUrl(['prompt' => 'none']));
        $this->assertSame('login_required', $this->protocolRedirectQuery($this->get($this->protocolAuthorizeUrl(['prompt' => 'none'])))['error']);
        $this->assertGuest($this->app->make(Repository::class)->get('lanyard.guard'));

        $this->withToken($someoneElse['access_token'])->getJson($this->protocolRoute('lanyard.userinfo'))->assertOk();
        $this->assertSame(0, $this->protocolLogoutTokens()->where('sid', $someoneElse['sid'])->count());
    }

    // Receiving signals.

    /** An app registered as a signal sender reports the person's credential compromised: the host signs them out, every app is told, and their tokens stop working. */
    public function test_a_received_credential_compromise_signal_ends_the_persons_host_session(): void
    {
        $person = $this->lanyardUser();
        $this->signInAt($person, $this->protocolLevels()->weakest());
        $signIn = $this->protocolSignIn($this->protocolApp);

        $this->protocolReceiveCompromiseOf($person);

        $this->assertSessionEndedFor([$signIn]);
        // As for signing out everywhere: this browser's next request signs it out, and then a silent sign in finds nobody.
        $this->get($this->protocolAuthorizeUrl(['prompt' => 'none']));
        $this->assertSame('login_required', $this->protocolRedirectQuery($this->get($this->protocolAuthorizeUrl(['prompt' => 'none'])))['error']);
        $this->assertGuest($this->app->make(Repository::class)->get('lanyard.guard'));
    }

    /** The app, registered as a signal sender, reports the person's credential compromised, and the IdP accepts it. */
    private function protocolReceiveCompromiseOf(Authenticatable $person): void
    {
        $issuer = $this->app->make(Tokens::class)->issuer();

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false || ! openssl_pkey_export($key, $privateKey) || ! is_string($privateKey) || ! is_array($details = openssl_pkey_get_details($key))) {
            throw new RuntimeException('OpenSSL made no key: '.openssl_error_string());
        }
        $jwk = ['kty' => 'EC', 'crv' => 'P-256', 'x' => Base64Url::encode(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)), 'y' => Base64Url::encode(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT))];

        $this->app->make(Senders::class)->save('https://app.example', [
            'jwks' => (string) json_encode(['keys' => [$jwk]]),
            'event_types' => [Effects::CREDENTIAL_COMPROMISE],
            'client_id' => $this->protocolApp->id,
        ]);
        $set = JWT::encode([
            'iss' => 'https://app.example',
            'aud' => $issuer,
            'iat' => $this->app->make(ClockInterface::class)->now()->getTimestamp(),
            'jti' => (string) Str::uuid(),
            'sub_id' => ['format' => 'iss_sub', 'iss' => $issuer, 'sub' => $this->app->make(Subjects::class)->of($this->protocolApp, $person)],
            'events' => [Effects::CREDENTIAL_COMPROMISE => ['credential_type' => 'password']],
        ], $privateKey, 'ES256', head: ['typ' => 'secevent+jwt']);

        $this->call('POST', $this->protocolRoute('lanyard.signals'), server: ['CONTENT_TYPE' => 'application/secevent+jwt'], content: $set)
            ->assertStatus(202)->assertContent('');
    }

    // Signals: CAEP events to apps with a stream.

    public function test_an_ended_session_sends_session_revoked_with_its_sid_to_the_app_with_a_stream(): void
    {
        $this->app->make(Streams::class)->setByOperator($this->protocolApp, Stream::PUSH, 'https://app.example/ssf');
        $user = $this->lanyardUser();
        $this->signInAt($user, $this->protocolLevels()->weakest());
        $signIns = [$this->protocolSignIn($this->protocolApp), $this->protocolSignIn($this->protocolOtherApp)];

        $this->endHostSessionTheHostsWay();

        $sets = collect(Http::recorded())
            ->map(fn (array $exchange) => $exchange[0])
            ->filter(fn (SentRequest $request) => $request->url() === 'https://app.example/ssf')
            ->map(fn (SentRequest $request) => $this->protocolVerify($request->body() ?: 'an empty body'))
            ->values();

        $this->assertCount(1, $sets, 'One SET, to the app with a stream.');
        $this->assertArrayHasKey(Streams::SESSION_REVOKED, $sets[0]['events']);
        $this->assertSame([
            'format' => 'complex',
            'user' => ['format' => 'iss_sub', 'iss' => $this->app->make(Tokens::class)->issuer(), 'sub' => $this->app->make(Subjects::class)->of($this->protocolApp, $user)],
            'session' => ['format' => 'opaque', 'id' => $signIns[0]['sid']],
        ], $sets[0]['sub_id']);
        $this->assertSessionEndedFor($signIns);
    }

    /** The person changes their password the host's way: a change, or a reset by a link, from wherever the host does it. */
    abstract protected function changePasswordTheHostsWay(Authenticatable $user): void;

    public function test_a_password_changed_the_hosts_way_sends_credential_change_to_the_app_with_a_stream(): void
    {
        $this->app->make(Streams::class)->setByOperator($this->protocolApp, Stream::PUSH, 'https://app.example/ssf');
        $user = $this->lanyardUser();
        $this->signInAt($user, $this->protocolLevels()->weakest());
        $this->protocolSignIn($this->protocolApp);
        $this->protocolSignIn($this->protocolOtherApp);

        $this->changePasswordTheHostsWay($user);

        $changes = collect(Http::recorded())
            ->map(fn (array $exchange) => $exchange[0])
            ->filter(fn (SentRequest $request) => $request->url() === 'https://app.example/ssf')
            ->map(fn (SentRequest $request) => $this->protocolVerify($request->body() ?: 'an empty body'))
            ->filter(fn (array $set) => isset($set['events'][Streams::CREDENTIAL_CHANGE]))
            ->values();

        $this->assertCount(1, $changes, 'One credential-change, to the app with a stream.');
        $change = $changes[0]['events'][Streams::CREDENTIAL_CHANGE];
        $this->assertSame(['password', 'update'], [$change['credential_type'], $change['change_type']]);
        $this->assertSame([
            'format' => 'complex',
            'user' => ['format' => 'iss_sub', 'iss' => $this->app->make(Tokens::class)->issuer(), 'sub' => $this->app->make(Subjects::class)->of($this->protocolApp, $user)],
        ], $changes[0]['sub_id']);
    }

    // Signals in and out.

    /**
     * A received compromise reaches every app with a stream where the person
     * has a grant, one SET each: the app they're signed in to by its sid, as
     * their session ends; the other, where their session already ended, by
     * the person alone.
     */
    public function test_a_received_compromise_signal_sends_session_revoked_to_apps_with_a_stream(): void
    {
        $person = $this->lanyardUser();
        $this->signInAt($person, $this->protocolLevels()->weakest());
        $this->protocolSignIn($this->protocolOtherApp);
        $this->endHostSessionTheHostsWay();
        $this->signInAt($person, $this->protocolLevels()->weakest());
        $signIn = $this->protocolSignIn($this->protocolApp);
        $this->app->make(Streams::class)->setByOperator($this->protocolApp, Stream::PUSH, 'https://app.example/ssf');
        $this->app->make(Streams::class)->setByOperator($this->protocolOtherApp, Stream::PUSH, 'https://other-app.example/ssf');

        $this->protocolReceiveCompromiseOf($person);

        $sets = fn (string $url, Client $client) => collect(Http::recorded())
            ->map(fn (array $exchange) => $exchange[0])
            ->filter(fn (SentRequest $request) => $request->url() === $url)
            ->map(fn (SentRequest $request) => $this->protocolVerify($request->body() ?: 'an empty body', $client))
            ->values();
        $user = fn (Client $client) => ['format' => 'iss_sub', 'iss' => $this->app->make(Tokens::class)->issuer(), 'sub' => $this->app->make(Subjects::class)->of($client, $person)];

        $toApp = $sets('https://app.example/ssf', $this->protocolApp);
        $this->assertCount(1, $toApp, 'One SET to the app the person is signed in to.');
        $this->assertArrayHasKey(Streams::SESSION_REVOKED, $toApp[0]['events']);
        $this->assertSame(['format' => 'complex', 'user' => $user($this->protocolApp), 'session' => ['format' => 'opaque', 'id' => $signIn['sid']]], $toApp[0]['sub_id']);

        $toOtherApp = $sets('https://other-app.example/ssf', $this->protocolOtherApp);
        $this->assertCount(1, $toOtherApp, 'One SET to the app where the person has a grant and no live session.');
        $this->assertArrayHasKey(Streams::SESSION_REVOKED, $toOtherApp[0]['events']);
        $this->assertSame(['format' => 'complex', 'user' => $user($this->protocolOtherApp)], $toOtherApp[0]['sub_id']);
    }

    // Agents with access, signals and revocation: an agent's token for the app's resource.

    /** Withdrawn on the person's "your agents" list, the agent's tokens and its chain stop working. */
    public function test_withdrawing_an_agent_revokes_its_tokens_and_chain(): void
    {
        $this->signInAt($this->lanyardUser(), $this->protocolLevels()->weakest());
        $agent = $this->protocolAgent();
        $rotated = $this->protocolRefresh($this->protocolAgentTokens($agent)['refresh_token'], $agent)->assertOk()->json();
        $this->protocolIntrospect($rotated['access_token'])->assertOk()->assertJson(['active' => true]);

        $this->post($this->protocolRoute('lanyard.agents.revoke'), ['client_id' => $agent->id])->assertStatus(303);

        $this->protocolIntrospect($rotated['access_token'])->assertOk()->assertExactJson(['active' => false]);
        $this->protocolRefresh($rotated['refresh_token'], $agent)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->assertFalse(AccessToken::query()->where('client_id', $agent->id)->where('revoked', false)->exists());
        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists());
    }

    /**
     * The person's access to the app whose resource the agent's token is
     * for expires, and nothing has acted on that yet (the sweep):
     * introspection and the refresh ask for themselves.
     */
    public function test_losing_access_at_the_resources_app_makes_introspection_inactive_and_the_refresh_fail(): void
    {
        $user = $this->lanyardUser();
        $this->protocolAdmitOnlyThoseAssigned();
        $this->protocolGiveAccessThroughAGroup($user, '+1 minute');
        $this->signInAt($user, $this->protocolLevels()->weakest());
        $agent = $this->protocolAgent();
        $rotated = $this->protocolRefresh($this->protocolAgentTokens($agent)['refresh_token'], $agent)->assertOk()->json();
        $this->protocolIntrospect($rotated['access_token'])->assertOk()->assertJson(['active' => true]);

        $this->travel(1)->minutes();

        $this->protocolIntrospect($rotated['access_token'])->assertOk()->assertExactJson(['active' => false]);
        $this->protocolRefresh($rotated['refresh_token'], $agent)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists(), 'The refusal revoked the chain.');
    }

    /** An agent registered for the resource scope and refresh tokens, and the app owning the resource https://app.example/mcp. */
    private function protocolAgent(): Client
    {
        $this->app->make(Resources::class)->set($this->protocolApp, ['https://app.example/mcp']);
        $agent = $this->app->make(Clients::class)->register($this->app->make(ClientRegistrations::class)->make(
            name: 'agent',
            redirectUris: ['https://agent.example/callback'],
            scopes: ['openid', 'mcp:use'],
            secret: $this->protocolSecretFor('agent'),
            access: ClientAccess::Everyone,
        ));
        $this->app->make(Clients::class)->setRefreshTokens($agent, true);

        return $agent;
    }

    /** @return array{access_token: string, refresh_token: string} the agent's tokens for the app's resource, without openid */
    private function protocolAgentTokens(Client $agent): array
    {
        $tokens = $this->protocolExchange($this->protocolCode(['scope' => 'mcp:use', 'resource' => 'https://app.example/mcp'], $agent), $agent)->assertOk()->json();
        $this->assertArrayHasKey('refresh_token', $tokens);

        return $tokens;
    }

    /** @return TestResponse<Response> the app asking who the token is for */
    private function protocolIntrospect(string $token): TestResponse
    {
        return $this->post($this->protocolRoute('lanyard.introspect'), [
            'token' => $token,
            'client_id' => $this->protocolApp->id,
            'client_secret' => $this->protocolSecret($this->protocolApp),
        ]);
    }
}
