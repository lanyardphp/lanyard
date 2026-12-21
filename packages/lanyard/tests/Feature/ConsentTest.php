<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Testing\TestResponse;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Consent\Consents;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;
use Lanyard\Support\Base64Url;
use Lanyard\Testing\FakeHost;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Consent: a third party asks until every
 * scope it asks for is allowed, per resource; a first-party client never
 * does unless it asks (prompt=consent); a public client sending the code to
 * this device always gets an interaction, remembered consent or not. The
 * page's answer, approve or deny, counts once and only for its own request.
 * The CSRF check is in the starter's ConsentTest, the page on every host in
 * the shared suite.
 */
final class ConsentTest extends TestCase
{
    use RunsCommands;
    use SignsIn;

    private Client $first;

    private Client $third;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->first = $this->registerApp('app');
        $this->third = $this->registerApp('third');
        app(Clients::class)->setFirstParty($this->third, false);
        $this->ada = User::fixture('Ada');
        $this->host()->signIn($this->ada);
    }

    public function test_a_third_party_asks_and_an_approval_gives_a_code_and_is_remembered(): void
    {
        $page = $this->get($this->authorizeUrl($this->third));

        $this->assertConsentPage($page, 'Allow third?');
        $page->assertViewIs('lanyard::consent')
            ->assertSeeText('third wants to sign you in with your Laravel account. It will be able to:')
            ->assertSeeText('Sign you in')->assertSeeText('See your email address')->assertSeeText('See your name')
            ->assertSeeText('Sends you back to')->assertSeeText('third.example')
            ->assertDontSeeText('allowed before')->assertDontSeeText('Published by')->assertDontSeeText('runs on your device')
            ->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");

        $back = $this->answer($page, 'approve');

        $back->assertStatus(303);
        $this->assertSame($this->queryOf($this->authorizeUrl($this->third)), $this->queryOf((string) $back->headers->get('Location')), 'Back to the very request.');
        $this->assertArrayHasKey('code', $this->redirectQuery($this->get((string) $back->headers->get('Location')), $this->third));
        $this->assertSame(['openid', 'email', 'profile'], $this->remembered($this->third));
    }

    public function test_a_first_party_client_doesnt_ask(): void
    {
        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($this->authorizeUrl($this->first)), $this->first));
        $this->assertSame([], $this->remembered($this->first));
    }

    public function test_prompt_consent_always_asks(): void
    {
        $this->assertConsentPage($this->get($this->authorizeUrl($this->first, ['prompt' => 'consent'])), 'Allow app?');

        $this->approve($this->third);
        $this->assertConsentPage($this->get($this->authorizeUrl($this->third, ['prompt' => 'consent'])), 'Allow third?');

        $page = $this->get($this->authorizeUrl($this->first, ['prompt' => 'consent']));
        $this->assertArrayHasKey('code', $this->redirectQuery($this->get((string) $this->answer($page, 'approve')->headers->get('Location')), $this->first));
        $this->assertSame(['openid', 'email', 'profile'], $this->remembered($this->first), 'An approval is remembered at a first-party client too.');
    }

    public function test_remembered_consent_skips_the_page_and_a_scope_beyond_it_asks_again(): void
    {
        $this->approve($this->third, ['scope' => 'openid email']);

        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($this->authorizeUrl($this->third, ['scope' => 'openid email'])), $this->third));
        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($this->authorizeUrl($this->third, ['scope' => 'openid'])), $this->third), 'Fewer is covered.');

        $page = $this->get($this->authorizeUrl($this->third));
        $this->assertConsentPage($page, 'Allow third?');
        $page->assertSeeTextInOrder(['Sign you in', '(allowed before)', 'See your email address', '(allowed before)', 'See your name', 'Sends you back to']);
        $this->assertSame(2, substr_count((string) $page->getContent(), '(allowed before)'), 'Only those allowed before are marked.');

        $this->get((string) $this->answer($page, 'approve')->headers->get('Location'));
        $this->assertSame(['openid', 'email', 'profile'], $this->remembered($this->third), 'Added to what was allowed before.');
    }

    public function test_a_resource_beyond_the_remembered_consent_asks_again(): void
    {
        $owner = $this->registerApp('owner');
        app(Resources::class)->set($owner, ['https://owner.example/mcp']);
        $agent = app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'agent',
            redirectUris: ['https://agent.example/callback'],
            scopes: ['openid', 'mcp:use'],
            secret: $this->secretOf('agent'),
            access: ClientAccess::Everyone,
        ));
        app(Clients::class)->setFirstParty($agent, false);
        $this->approve($agent, ['scope' => 'openid']);
        $forResource = ['scope' => 'mcp:use', 'resource' => 'https://owner.example/mcp'];

        $page = $this->get($this->authorizeUrl($agent, $forResource));

        $this->assertConsentPage($page, 'Allow agent?');
        $page->assertSeeText('agent wants to use owner for you. It will be able to:')->assertSeeText('Let an AI agent use an app for you');
        $this->get((string) $this->answer($page, 'approve')->headers->get('Location'))->assertRedirect();
        $this->assertSame(['mcp:use'], $this->remembered($agent, 'https://owner.example/mcp'));
        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($this->authorizeUrl($agent, $forResource)), $agent), 'Remembered for that resource.');
    }

    public function test_deny_answers_access_denied_at_the_redirect_uri_and_remembers_nothing(): void
    {
        $back = $this->answer($this->get($this->authorizeUrl($this->third)), 'deny');

        $query = $this->redirectQuery($this->get((string) $back->headers->get('Location')), $this->third);

        $this->assertSame(['error' => 'access_denied', 'error_description' => 'The user denied the request.', 'state' => 'the-state', 'iss' => 'https://idp.example'], $query);
        $this->assertSame([], $this->remembered($this->third));
        $this->assertSame(0, AuthCode::query()->count());
        $this->assertConsentPage($this->get($this->authorizeUrl($this->third)), 'Allow third?', 'A denial counts once.');
    }

    public function test_only_decision_approve_approves(): void
    {
        $page = $this->get($this->authorizeUrl($this->third));
        $form = $this->consentForm($page);

        foreach (['none' => [], 'Approve' => ['decision' => 'Approve'], 'an array' => ['decision' => ['approve']]] as $what => $answer) {
            $back = $this->post(route('lanyard.consent'), [...$form, ...$answer])->assertStatus(303);
            $this->assertSame('access_denied', $this->redirectQuery($this->get((string) $back->headers->get('Location')), $this->third)['error'] ?? null, $what);
        }
    }

    public function test_an_answer_counts_once_for_its_own_request_and_person_and_not_for_long(): void
    {
        $asked = $this->authorizeUrl($this->first, ['prompt' => 'consent']);
        $other = $this->authorizeUrl($this->first, ['prompt' => 'consent', 'state' => 'another-state']);
        $this->answer($this->get($asked), 'approve');

        $this->assertConsentPage($this->get($other), 'Allow app?', 'Not another request\'s answer.');
        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($asked), $this->first), 'Its own request still finds it.');
        $this->assertConsentPage($this->get($asked), 'Allow app?', 'Once.');

        $this->answer($this->get($asked), 'approve');
        $this->host()->signIn(User::fixture('Bob'));
        $this->assertConsentPage($this->get($asked), 'Allow app?', 'Not another person\'s answer.');

        $this->answer($this->get($asked), 'approve');
        $this->travel(601)->seconds();
        $this->assertConsentPage($this->get($asked), 'Allow app?', 'Not one older than ten minutes.');
    }

    public function test_coming_back_from_the_page_isnt_a_new_arrival_for_prompt_login(): void
    {
        $url = $this->authorizeUrl($this->third, ['prompt' => 'login']);
        $this->travel(5)->seconds();
        $this->get($url)->assertRedirect(FakeHost::STEP_UP_PATH);
        $this->host()->raise('low');
        $page = $this->get($url);
        $this->assertConsentPage($page, 'Allow third?');

        $this->travel(5)->seconds();

        $this->assertArrayHasKey('code', $this->redirectQuery($this->get((string) $this->answer($page, 'approve')->headers->get('Location')), $this->third));
    }

    public function test_a_guest_cant_answer(): void
    {
        $form = $this->consentForm($this->get($this->authorizeUrl($this->third)));
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->post(route('lanyard.consent'), [...$form, 'decision' => 'approve'])
            ->assertRedirect(FakeHost::LOGIN_PATH)
            ->assertHeader('X-Frame-Options', 'DENY');
        $this->assertSame([], $this->remembered($this->third));
    }

    public function test_a_public_client_on_this_device_always_gets_an_interaction(): void
    {
        $local = $this->publicClient('local', 'http://127.0.0.1/callback');
        app(Clients::class)->setFirstParty($local, false);
        $atPort = ['redirect_uri' => 'http://127.0.0.1:51234/callback'];
        $this->approve($local, $atPort);

        $page = $this->get($this->authorizeUrl($local, $atPort));

        $this->assertConsentPage($page, 'Allow local?', 'Remembered consent only pre-fills the page.');
        $this->assertSame(3, substr_count((string) $page->getContent(), '(allowed before)'));
        $page->assertSeeText('Sends you back to')->assertSeeText('127.0.0.1')->assertSeeText('This app runs on your device');
        $this->assertSame('consent_required', $this->redirectQuery($this->get($this->authorizeUrl($local, [...$atPort, 'prompt' => 'none'])), $local, 'http://127.0.0.1:51234/callback')['error']);
        $this->assertSame(1, AuthCode::query()->count(), 'Only the approval gave a code.');
    }

    public function test_a_first_party_public_client_on_this_device_gets_a_one_click_page(): void
    {
        $local = $this->publicClient('local', 'http://[::1]/callback');
        $loopback = ['redirect_uri' => 'http://[::1]:8080/callback'];

        $page = $this->get($this->authorizeUrl($local, $loopback));

        $this->assertConsentPage($page, 'Continue to local?');
        $page->assertSeeText('local is an app on this device. It asked to sign you in.')
            ->assertSee('<button type="submit" name="decision" value="approve">Continue to local</button>', false)
            ->assertSeeText('Cancel')->assertSeeText('This app runs on your device')->assertDontSeeText('It will be able to');
        $this->assertArrayHasKey('code', $this->redirectQuery($this->get((string) $this->answer($page, 'approve')->headers->get('Location')), $local, 'http://[::1]:8080/callback'));
        $this->assertConsentPage($this->get($this->authorizeUrl($local, $loopback)), 'Continue to local?', 'Every time.');
        $this->assertSame('interaction_required', $this->redirectQuery($this->get($this->authorizeUrl($local, [...$loopback, 'prompt' => 'none'])), $local, 'http://[::1]:8080/callback')['error']);
    }

    public function test_a_public_client_sending_the_code_elsewhere_or_a_confidential_one_on_this_device_isnt_asked(): void
    {
        $remote = $this->publicClient('remote', 'https://remote.example/callback');
        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($this->authorizeUrl($remote)), $remote));

        $this->first->forceFill(['redirect_uris' => ['http://127.0.0.1/callback']])->save();
        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($this->authorizeUrl($this->first)), $this->first, 'http://127.0.0.1/callback'));
    }

    public function test_prompt_none_at_a_third_party_answers_consent_required_until_it_has_consent(): void
    {
        $this->assertSame('consent_required', $this->redirectQuery($this->get($this->authorizeUrl($this->third, ['prompt' => 'none'])), $this->third)['error']);

        $this->approve($this->third);

        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($this->authorizeUrl($this->third, ['prompt' => 'none'])), $this->third));
    }

    /**
     * A silent request's hints (login_hint, the claims parameter's sub) are
     * compared only where a code would go: before consent the answer is the
     * same whoever they name, so a client nobody allowed learns nothing from
     * them, and a login_hint counts only with the email scope.
     */
    public function test_a_silent_requests_hints_answer_only_once_consent_has_passed(): void
    {
        $bob = User::fixture('Bob');
        $hints = [
            'own address' => ['login_hint' => (string) $this->ada->email],
            'another address' => ['login_hint' => (string) $bob->email],
            'unknown address' => ['login_hint' => 'nobody@example.test'],
            'another subject' => ['claims' => (string) json_encode(['id_token' => ['sub' => ['value' => 'someone-else']]])],
        ];
        $answer = fn (array $hint) => $this->redirectQuery($this->get($this->authorizeUrl($this->third, ['prompt' => 'none', ...$hint])), $this->third);
        $unhinted = $answer([]);

        $this->assertSame('consent_required', $unhinted['error']);

        foreach ($hints as $what => $hint) {
            $this->assertSame($unhinted, $answer($hint), $what);
        }

        $this->assertDatabaseCount('lanyard_subjects', 0);

        $this->approve($this->third);

        $this->assertArrayHasKey('code', $answer($hints['own address']));
        $this->assertSame('login_required', $answer($hints['another address'])['error']);
        $this->assertSame('login_required', $answer($hints['unknown address'])['error']);
        $this->assertSame('login_required', $answer($hints['another subject'])['error']);

        // Without the email scope the client won't get the address, so its hint is ignored.
        $this->assertArrayHasKey('code', $answer(['scope' => 'openid', ...$hints['another address']]));
    }

    /** Someone with no subject at the client yet isn't one a claims request names, even by a null value. */
    public function test_a_claims_sub_value_never_matches_someone_without_a_subject_yet(): void
    {
        $asking = fn (array $sub) => ['claims' => (string) json_encode(['id_token' => ['sub' => $sub]])];

        $this->assertSame('login_required', $this->redirectQuery($this->get($this->authorizeUrl($this->first, $asking(['value' => null]))), $this->first)['error']);
        $this->assertSame('login_required', $this->redirectQuery($this->get($this->authorizeUrl($this->first, $asking(['values' => [null]]))), $this->first)['error']);
        $this->assertDatabaseCount('lanyard_subjects', 0);

        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($this->authorizeUrl($this->first, $asking(['essential' => true]))), $this->first));
    }

    /**
     * Claims asked for by name (the claims parameter) go to a third party
     * only within the scopes this request asks for, which its consent
     * covers: one allowed openid alone gets no email or name that way, with
     * prompt=none too. A first-party client stays held to its registration.
     */
    public function test_a_third_party_gets_claims_asked_for_by_name_only_within_the_scopes_it_asked_for(): void
    {
        $this->approve($this->third, ['scope' => 'openid']);
        $asked = ['scope' => 'openid', 'prompt' => 'none', 'claims' => (string) json_encode(['id_token' => ['email' => null, 'name' => null], 'userinfo' => ['email' => null, 'name' => null]])];
        $released = function (Client $client) use ($asked): array {
            $tokens = $this->redeem($client, $this->redirectQuery($this->get($this->authorizeUrl($client, $asked)), $client)['code'])->assertOk();
            $userinfo = $this->withToken((string) $tokens->json('access_token'))->getJson(route('lanyard.userinfo'))->assertOk();

            return [$this->claim($tokens->json('id_token'), 'email'), $this->claim($tokens->json('id_token'), 'name'), $userinfo->json('email'), $userinfo->json('name')];
        };

        $this->assertSame(['', '', null, null], $released($this->third));
        $this->assertSame([$this->ada->email, 'Ada', $this->ada->email, 'Ada'], $released($this->first));
    }

    public function test_a_client_known_by_its_metadata_document_is_a_third_party_named_by_its_host(): void
    {
        $agent = Client::query()->forceCreate([
            'id' => 'https://agent.example/oauth/client.json',
            'name' => 'Agent',
            'secret' => null,
            'redirect_uris' => ['https://agent.example/callback'],
            'post_logout_redirect_uris' => [],
            'grant_types' => ['authorization_code'],
            'scopes' => ['openid', 'email', 'profile'],
            'access' => ClientAccess::Everyone,
        ]);

        $page = $this->get($this->authorizeUrl($agent));

        $this->assertConsentPage($page, 'Allow Agent?', 'Third party, whatever first_party says.');
        $page->assertSeeTextInOrder(['Published by', 'agent.example', 'Sends you back to', 'agent.example'])->assertDontSeeText('runs on your device');
    }

    public function test_third_party_and_first_party_on_both_commands(): void
    {
        $id = '019a9a00-0000-7000-8000-00000000000c';
        $registration = ['name' => 'cli', '--redirect-uri' => ['https://cli.example/callback'], '--id' => $id, '--secret' => $this->secretOf('cli'), '--access' => 'everyone'];
        $thirdParty = '"cli" is third party: each person is asked to consent before it gets anything, and again for anything more.';
        $firstParty = '"cli" is first party: nobody is asked to consent, unless it asks (prompt=consent) or runs on their device (a public client with a loopback redirect).';

        [$exitCode, $lines] = $this->runCommand('lanyard:client', [...$registration, '--third-party' => true]);
        $this->assertSame([0, true], [$exitCode, in_array($thirdParty, $lines, true)], implode("\n", $lines));
        $this->assertFalse(Client::query()->findOrFail($id)->first_party);

        [, $lines] = $this->runCommand('lanyard:client', $registration);
        $this->assertFalse(Client::query()->findOrFail($id)->first_party, 'Left out, it stays.');
        $this->assertNotContains($firstParty, $lines);

        [$exitCode, $lines] = $this->runCommand('lanyard:client-settings', ['client-id' => $id, '--first-party' => true]);
        $this->assertSame([0, true], [$exitCode, in_array($firstParty, $lines, true)], implode("\n", $lines));
        $this->assertTrue(Client::query()->findOrFail($id)->first_party);

        $this->runCommand('lanyard:client-settings', ['client-id' => $id, '--third-party' => true]);
        $this->assertFalse(Client::query()->findOrFail($id)->first_party);

        foreach (['lanyard:client' => $registration, 'lanyard:client-settings' => ['client-id' => $id]] as $command => $parameters) {
            $this->assertSame([1, ['ERROR  Give --third-party or --first-party, not both.']], $this->runCommand($command, [...$parameters, '--third-party' => true, '--first-party' => true]), $command);
        }

        $this->assertTrue(Client::query()->findOrFail($this->first->id)->first_party, 'A new client is first party.');
    }

    public function test_discovery_lists_prompt_consent(): void
    {
        $this->getJson('/.well-known/openid-configuration')->assertJsonPath('prompt_values_supported', ['none', 'login', 'consent']);
    }

    public function test_it_counts_the_people_who_allowed_each_client_once_whatever_the_resources(): void
    {
        $consents = app(Consents::class);
        $ada = (string) $this->ada->getKey();
        $grace = (string) User::fixture('Grace')->getKey();
        $consents->remember($ada, $this->third, null, ['openid']);
        $consents->remember($ada, $this->third, 'https://api.example/mcp', ['mcp:use']);
        $consents->remember($grace, $this->third, null, ['openid']);
        $consents->remember($grace, $this->first, null, ['openid']);
        $consents->withdraw($grace, $this->first->id);

        $this->assertSame([$this->third->id => 2], $consents->peopleAllowing());
    }

    /** @param  TestResponse<Response>  $page */
    private function assertConsentPage(TestResponse $page, string $heading, string $message = ''): void
    {
        $page->assertOk()->assertSee("<h1>{$heading}</h1>", false);
        $this->assertNotSame([], $this->consentForm($page), $message);
        $this->assertStringNotContainsString('code=', (string) $page->headers->get('Location'), $message);
    }

    /**
     * The person approves the request at the client through the page, and the code comes.
     *
     * @param  array<string, string>  $parameters
     */
    private function approve(Client $client, array $parameters = []): void
    {
        $back = $this->answer($this->get($this->authorizeUrl($client, $parameters)), 'approve');
        $this->get((string) $back->headers->get('Location'))->assertRedirect();
    }

    /**
     * What the page's form sends, with the person's decision.
     *
     * @param  TestResponse<Response>  $page
     * @return TestResponse<Response>
     */
    private function answer(TestResponse $page, string $decision): TestResponse
    {
        return $this->post(route('lanyard.consent'), [...$this->consentForm($page), 'decision' => $decision])->assertStatus(303);
    }

    /**
     * @param  TestResponse<Response>  $page
     * @return array<string, string> the hidden fields of the form posting to the consent route
     */
    private function consentForm(TestResponse $page): array
    {
        $html = (string) $page->getContent();

        if (preg_match('/<form method="post" action="'.preg_quote(e(route('lanyard.consent')), '/').'"[^>]*>(.*?)<\/form>/s', $html, $form) !== 1) {
            return [];
        }

        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $form[1], $inputs, PREG_SET_ORDER);

        return collect($inputs)->mapWithKeys(fn (array $input) => [html_entity_decode($input[1]) => html_entity_decode($input[2], ENT_QUOTES | ENT_HTML5)])->all();
    }

    /** @return list<string> */
    private function remembered(Client $client, ?string $resource = null): array
    {
        return app(Consents::class)->remembered((string) $this->ada->getAuthIdentifier(), $client, $resource);
    }

    private function publicClient(string $name, string $redirectUri): Client
    {
        $client = $this->registerApp($name);
        $client->forceFill(['secret' => null, 'redirect_uris' => [$redirectUri]])->save();

        return $client;
    }

    /** @param  array<string, string>  $parameters  the authorize request's, changed */
    private function authorizeUrl(Client $client, array $parameters = []): string
    {
        return route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid email profile',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ]);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, string> the query the client's redirect URI is given
     */
    private function redirectQuery(TestResponse $response, Client $client, ?string $redirectUri = null): array
    {
        $location = (string) $response->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(($redirectUri ?? $client->redirect_uris[0]).'?', $location);

        return $this->queryOf($location);
    }

    /** @return array<string, string> */
    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }
}
