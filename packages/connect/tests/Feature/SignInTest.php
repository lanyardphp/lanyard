<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Lanyard\Connect\OidcClient;
use Lanyard\Connect\OidcClients;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\Fixtures\User;
use Lanyard\Connect\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class SignInTest extends TestCase
{
    #[Test]
    public function it_signs_in_with_pkce_state_and_nonce_and_ties_the_session_to_the_providers(): void
    {
        $idp = new FakeIdp;
        $query = $this->authorizeQuery($this->get('/login'));

        $this->assertSame([
            'response_type' => 'code',
            'client_id' => FakeIdp::CLIENT_ID,
            'redirect_uri' => route('oidc.callback'),
            'scope' => 'openid email profile',
            'code_challenge_method' => 'S256',
        ], array_intersect_key($query, array_flip(['response_type', 'client_id', 'redirect_uri', 'scope', 'code_challenge_method'])));
        $this->assertGreaterThan(30, strlen($query['state']));
        $this->assertGreaterThan(30, strlen($query['nonce']));

        $this->answer($idp, $query)->assertRedirect(url('/'));

        $this->assertAuthenticatedAs(User::sole());
        $this->assertSame($query['code_challenge'], OidcClient::base64url(hash('sha256', $idp->tokenRequests[0]['code_verifier'], true)));
        $this->assertSame(['issuer' => 'https://idp.example', 'sub' => 'pairwise-sub-1', 'user_id' => (string) User::sole()->id], (array) DB::table('sso_identities')->select('issuer', 'sub', 'user_id')->sole());
        $this->assertSame(['provider' => 'default', 'sub' => 'pairwise-sub-1', 'sid' => 'idp-session-1', 'session_id' => session()->getId()], (array) DB::table('sso_sessions')->select('provider', 'sub', 'sid', 'session_id')->sole());
        $this->assertSame('Alice', session('oidc.claims.name'));
        $this->assertSame('aal2', session('oidc.claims.acr'));
    }

    #[Test]
    public function it_authenticates_at_the_token_endpoint_with_http_basic_never_with_the_secret_in_the_body(): void
    {
        $idp = new FakeIdp(config: ['client_secret' => 'se/cr+et %']);

        $this->signIn($idp)->assertRedirect(url('/'));

        $this->assertSame(['Basic '.base64_encode('client-a:se%2Fcr%2Bet+%25')], $idp->tokenAuthorizations);
        $this->assertArrayNotHasKey('client_secret', $idp->tokenRequests[0]);
        $this->assertArrayNotHasKey('client_id', $idp->tokenRequests[0]);
    }

    #[Test]
    public function the_standard_profile_signs_in_without_a_session_id(): void
    {
        $this->signIn(new FakeIdp, ['sid' => null])->assertRedirect(url('/'));

        $this->assertAuthenticated();
        $this->assertNull(DB::table('sso_sessions')->sole()->sid);
    }

    #[Test]
    public function the_lanyard_profile_refuses_an_id_token_without_a_session_id(): void
    {
        $this->signIn(new FakeIdp(config: ['profile' => 'lanyard']), ['sid' => null])
            ->assertSessionHas('error', 'Sign in failed: The IdP gave no session ID.');

        $this->assertGuest();
    }

    #[Test]
    public function it_signs_in_with_the_id_tokens_claims_when_userinfo_answers_429(): void
    {
        $idp = new FakeIdp;
        $idp->userinfoStatus = 429;

        $this->signIn($idp, ['name' => 'Alice From The ID Token'])->assertRedirect(url('/'));

        $this->assertAuthenticated();
        $this->assertSame('Alice From The ID Token', session('oidc.claims.name'));
        $this->assertNull(session('oidc.claims.email'));
    }

    #[Test]
    public function it_refuses_a_sign_in_whose_access_token_userinfo_refuses_otherwise(): void
    {
        $idp = new FakeIdp;
        $idp->userinfoStatus = 401;

        $this->signIn($idp)->assertSessionHas('error', 'Sign in failed: The IdP refused the access token at userinfo: 401');

        $this->assertGuest();
    }

    #[Test]
    public function it_refuses_userinfo_about_anyone_but_the_subject_of_the_id_token(): void
    {
        $idp = new FakeIdp;
        $idp->userinfo = ['sub' => 'someone-else'];

        $this->signIn($idp)->assertSessionHas('error', 'Sign in failed: Userinfo is about someone else.');

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    #[Test]
    public function it_explains_on_a_page_that_sign_in_is_unavailable_when_discovery_names_another_issuer(): void
    {
        new FakeIdp(issuer: 'https://other.example');
        Http::fake(['https://idp.example/*' => Http::response(['issuer' => 'https://evil.example'])]);
        config(['lanyard-connect.providers.default.issuer' => 'https://idp.example']);

        $this->get('/login')->assertStatus(502)->assertSee('Sign in is unavailable')->assertSee('The discovery document names a different issuer.');
        $this->get('/login')->assertStatus(502);

        Http::assertSentCount(2);
    }

    #[Test]
    public function it_refuses_an_authorization_response_from_another_issuer_before_redeeming_its_code(): void
    {
        $idp = new FakeIdp;

        $this->answer($idp, $this->authorizeQuery($this->get('/login')), response: ['iss' => 'https://idp.example.evil'])
            ->assertSessionHas('error', 'Sign in failed: the answer did not come from the identity provider.');
        $this->answer($idp, $this->authorizeQuery($this->get('/login')), response: ['iss' => null])
            ->assertSessionHas('error', 'Sign in failed: the answer did not come from the identity provider.');

        $this->assertGuest();
        $this->assertSame([], $idp->tokenRequests);
    }

    #[Test]
    public function it_takes_a_response_without_iss_from_a_provider_that_does_not_say_it_sends_one(): void
    {
        $idp = new FakeIdp;
        $idp->metadata = [];

        $this->answer($idp, $this->authorizeQuery($this->get('/login')), response: ['iss' => null])->assertRedirect(url('/'));

        $this->assertAuthenticated();
    }

    /** @param  array<string, string>|null  $map */
    #[Test]
    #[DataProvider('acrValues')]
    public function it_maps_the_providers_acr_values_to_the_apps(string $profile, ?array $map, string $acr, ?string $expected): void
    {
        $this->signIn(new FakeIdp(config: ['profile' => $profile, 'acr' => $map]), ['acr' => $acr])->assertRedirect(url('/'));

        $this->assertSame($expected, session('oidc.claims.acr'));
    }

    /** @return array<string, array{string, array<string, string>|null, string, string|null}> */
    public static function acrValues(): array
    {
        return [
            'standard keeps any value' => ['standard', null, 'urn:example:loa:2', 'urn:example:loa:2'],
            'lanyard keeps its levels' => ['lanyard', null, 'aal3', 'aal3'],
            'lanyard drops other values' => ['lanyard', null, 'urn:example:loa:2', null],
            'a map renames a value it names' => ['standard', ['urn:example:loa:2' => 'mfa'], 'urn:example:loa:2', 'mfa'],
            'a map drops a value it does not name' => ['standard', ['urn:example:loa:2' => 'mfa'], 'urn:example:loa:9', null],
        ];
    }

    #[Test]
    public function it_refuses_a_state_it_never_issued_or_already_used(): void
    {
        $idp = new FakeIdp;
        $query = $this->authorizeQuery($this->get('/login'));

        $this->answer($idp, [...$query, 'state' => 'forged'])->assertSessionHas('error');
        $this->assertGuest();

        $this->answer($idp, $query);
        $this->assertAuthenticated();
        auth()->logout();

        $this->answer($idp, $query)->assertSessionHas('error', 'That sign in link expired or was not started here. Try again.');
        $this->assertGuest();
    }

    #[Test]
    public function it_refuses_a_sign_in_started_more_than_ten_minutes_ago(): void
    {
        $idp = new FakeIdp;
        $query = $this->authorizeQuery($this->get('/login'));

        $this->travel(601)->seconds();
        $now = now()->getTimestamp();

        $this->answer($idp, $query, ['iat' => $now, 'exp' => $now + 300])
            ->assertSessionHas('error', 'That sign in link expired or was not started here. Try again.');
        $this->assertGuest();
    }

    #[Test]
    public function it_refuses_a_callback_whose_parameters_arent_text_instead_of_failing_with_a_500(): void
    {
        $idp = new FakeIdp;

        $this->get('/auth/callback?state[]=x')->assertSessionHas('error', 'That sign in link expired or was not started here. Try again.');

        foreach (['code', 'error'] as $parameter) {
            $query = $this->authorizeQuery($this->get('/login'));

            $this->get('/auth/callback?'.http_build_query(['state' => $query['state'], 'iss' => $idp->issuer, $parameter => ['x']]))
                ->assertRedirect(url('/'))->assertSessionHas('error', 'Sign in failed: The IdP refused the code: invalid_grant');
        }

        $this->assertGuest();
    }

    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    public function it_signs_in_with_the_provider_the_sign_in_went_to(): void
    {
        new FakeIdp;
        $other = new FakeIdp('other', 'https://other.example');

        $query = $this->authorizeQuery($this->get('/login/other'), 'https://other.example');
        $this->answer($other, $query)->assertRedirect(url('/'));

        $this->assertSame('other', session('oidc.provider'));
        $this->assertSame('https://other.example', DB::table('sso_identities')->sole()->issuer);
        $this->assertSame('other', DB::table('sso_sessions')->sole()->provider);
        $this->get('/login/unknown')->assertNotFound();
    }

    #[Test]
    public function one_provider_keeps_the_callback_path_and_refuses_its_name_after_it(): void
    {
        $idp = new FakeIdp;
        $query = $this->authorizeQuery($this->get('/login'));
        $this->assertSame(url('/auth/callback'), $query['redirect_uri']);

        $this->answer($idp, [...$query, 'redirect_uri' => url('/auth/callback/default')])
            ->assertSessionHas('error', 'Sign in failed: the answer did not come from the identity provider.');

        $this->assertGuest();
        $this->assertSame([], $idp->tokenRequests);
    }

    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    public function with_two_providers_each_one_the_default_too_is_sent_its_own_redirect_uri(): void
    {
        $idp = new FakeIdp;
        $other = new FakeIdp('other', 'https://other.example');

        $this->assertSame(url('/auth/callback/default'), $this->authorizeQuery($this->get('/login'))['redirect_uri']);
        $this->assertSame(url('/auth/callback/other'), $this->authorizeQuery($this->get('/login/other'), $other->issuer)['redirect_uri']);
        $this->assertSame(url('/auth/callback/other'), $this->authorizeQuery($this->get('/auth/initiate-login?'.http_build_query(['iss' => $other->issuer])), $other->issuer)['redirect_uri']);
        $this->get('/auth/callback/unknown')->assertNotFound();

        $this->signIn($idp)->assertRedirect(url('/'));
        $this->assertAuthenticated();
        $this->assertSame(url('/auth/callback/default'), $idp->tokenRequests[0]['redirect_uri']);
    }

    /** Routes only take the providers configured when the app boots. */
    protected function withAProviderNamedLikeAPattern(Application $app): void
    {
        $app['config']->set('lanyard-connect.providers.eu+acme', []);
    }

    #[Test]
    #[DefineEnvironment('withAProviderNamedLikeAPattern')]
    public function a_provider_name_with_pattern_characters_is_matched_as_written(): void
    {
        new FakeIdp;
        $acme = new FakeIdp('eu+acme', 'https://acme.example');

        $query = $this->authorizeQuery($this->get('/login/eu+acme'), $acme->issuer);
        $this->assertSame(url('/auth/callback/eu+acme'), $query['redirect_uri']);
        $this->answer($acme, $query)->assertRedirect(url('/'));

        $this->assertAuthenticated();
        $this->assertSame('eu+acme', session('oidc.provider'));
        $this->get('/login/euuacme')->assertNotFound();
        $this->post('/api/oidc/backchannel-logout/eu+acme', ['logout_token' => $acme->logoutToken()])->assertOk();
    }

    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    public function with_two_providers_an_email_first_sign_in_sends_the_provider_its_own_redirect_uri(): void
    {
        $other = new FakeIdp('other', 'https://other.example');

        $query = $this->emailFirstWith($other);
        $this->assertSame(url('/auth/callback/other'), $query['redirect_uri']);

        $this->answer($other, $query, ['email' => 'bob@company.com', 'email_verified' => true])->assertRedirect(url('/'));
        $this->assertAuthenticated();
        $this->assertSame(url('/auth/callback/other'), $other->tokenRequests[0]['redirect_uri']);
    }

    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    public function with_two_providers_a_link_sends_the_provider_its_own_redirect_uri(): void
    {
        $other = new FakeIdp('other', 'https://other.example');

        $query = $this->linkWith($other);
        $this->assertSame(url('/auth/callback/other'), $query['redirect_uri']);

        $this->answer($other, $query)->assertSessionMissing('error');
        $this->assertSame(url('/auth/callback/other'), $other->tokenRequests[0]['redirect_uri']);
        $this->assertSame(1, DB::table('sso_identities')->where('issuer', $other->issuer)->count());
    }

    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    public function with_two_providers_an_answer_at_the_callback_path_alone_is_refused_for_either(): void
    {
        $providers = ['default' => new FakeIdp, 'other' => new FakeIdp('other', 'https://other.example')];
        $providers['default']->metadata = $providers['other']->metadata = [];

        foreach ($providers as $idp) {
            // Host code that starts a sign in itself with the route alone.
            $query = $this->queryOf(app(OidcClients::class)->for($idp->provider)->beginSignIn(route('oidc.callback')));
            $this->assertSame(url('/auth/callback'), $query['redirect_uri']);

            $this->answer($idp, $query, response: ['iss' => null])
                ->assertSessionHas('error', 'Sign in failed: the answer did not come from the identity provider.');
        }

        $this->assertGuest();
        $this->assertSame([], $providers['default']->tokenRequests);
        $this->assertSame([], $providers['other']->tokenRequests);
    }

    /**
     * A mix-up (OAuth 2.0 Security BCP 4.4): the hostile provider sends the
     * victim's sign in on to the honest one, which sends no iss and answers
     * at its own redirect URI. Its code must never reach the hostile
     * provider's token endpoint, whichever of the two is the default, and
     * however the sign in started.
     *
     * @param  'login'|'initiate-login'|'step-up'|'email'|'link'  $start
     */
    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    #[DataProvider('mixUps')]
    public function an_answer_at_another_providers_redirect_uri_is_refused_before_its_code_goes_anywhere(string $honest, string $hostile, string $start): void
    {
        $providers = $this->honestAndHostile();
        $honestRedirectUri = $this->authorizeQuery($this->get($this->loginPath($honest)), $providers[$honest]->issuer)['redirect_uri'];

        $victim = match ($start) {
            'login' => $this->authorizeQuery($this->get($this->loginPath($hostile)), $providers[$hostile]->issuer),
            'initiate-login' => $this->authorizeQuery($this->get('/auth/initiate-login?'.http_build_query(['iss' => $providers[$hostile]->issuer])), $providers[$hostile]->issuer),
            'step-up' => $this->stepUpWith($providers[$hostile]),
            'email' => $this->emailFirstWith($providers[$hostile]),
            'link' => $this->linkWith($providers[$hostile]),
        };
        $signedIn = auth()->id();
        $providers[$hostile]->tokenRequests = [];

        $this->get($honestRedirectUri.'?'.http_build_query(['code' => 'code-of-the-honest-one', 'state' => $victim['state']]))
            ->assertSessionHas('error', 'Sign in failed: the answer did not come from the identity provider.');

        $this->assertSame($signedIn, auth()->id());
        $this->assertSame([], $providers['default']->tokenRequests);
        $this->assertSame([], $providers['other']->tokenRequests);
        $this->assertArrayNotHasKey($victim['state'], session('oidc.flows'));
    }

    /** @return array<string, array{string, string, 'login'|'initiate-login'|'step-up'|'email'|'link'}> the honest provider, the hostile one, how the victim's sign in starts */
    public static function mixUps(): array
    {
        $cases = [];

        foreach (['login', 'initiate-login', 'step-up', 'email', 'link'] as $start) {
            $cases["the default one is honest, {$start}"] = ['default', 'other', $start];
            $cases["the other one is honest, {$start}"] = ['other', 'default', $start];
        }

        return $cases;
    }

    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    public function an_error_at_another_providers_redirect_uri_is_refused_too(): void
    {
        $providers = $this->honestAndHostile();
        $silent = $this->queryOf(app(OidcClients::class)->for('other')->beginSignIn(route('oidc.callback', ['provider' => 'other']), ['prompt' => 'none']));

        $this->get(url('/auth/callback/default').'?'.http_build_query(['error' => 'login_required', 'state' => $silent['state']]))
            ->assertRedirect(url('/'))->assertSessionHas('error', 'Sign in failed: the answer did not come from the identity provider.');

        $this->assertGuest();
        $this->assertSame([], $providers['default']->tokenRequests);
        $this->assertSame([], $providers['other']->tokenRequests);
    }

    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    public function a_sign_in_begun_through_the_clients_goes_to_the_providers_own_redirect_uri(): void
    {
        new FakeIdp;
        new FakeIdp('other', 'https://other.example');

        $url = app(OidcClients::class)->beginSignIn('other', ['prompt' => 'none'], url('/dashboard'), '7', 'example.org');
        $query = $this->queryOf($url);
        $flow = session('oidc.flows')[$query['state']];

        $this->assertStringStartsWith('https://other.example/', $url);
        $this->assertSame(url('/auth/callback/other'), $query['redirect_uri']);
        $this->assertSame('none', $query['prompt']);
        $this->assertSame(['other', url('/auth/callback/other'), 'none', url('/dashboard'), '7', 'example.org'], [$flow['provider'], $flow['redirect_uri'], $flow['prompt'], $flow['intended'], $flow['link_to'], $flow['domain']]);
    }

    /** @return array{default: FakeIdp, other: FakeIdp} two providers that send no iss */
    private function honestAndHostile(): array
    {
        $providers = ['default' => new FakeIdp, 'other' => new FakeIdp('other', 'https://other.example')];
        $providers['default']->metadata = $providers['other']->metadata = [];

        return $providers;
    }

    private function loginPath(string $provider): string
    {
        return $provider === 'default' ? '/login' : "/login/{$provider}";
    }

    /**
     * Signed in with the provider long ago, the danger zone sends the person back to it.
     *
     * @return array<string, string> the step-up's authorize request's query
     */
    private function stepUpWith(FakeIdp $idp): array
    {
        $this->signIn($idp, ['auth_time' => time() - 400])->assertRedirect(url('/'));
        $this->assertAuthenticated();

        return $this->authorizeQuery($this->get('/danger'), $idp->issuer);
    }

    /**
     * An email-first sign in at the provider's SSO domain.
     *
     * @return array<string, string> its authorize request's query
     */
    private function emailFirstWith(FakeIdp $idp): array
    {
        config(['lanyard-connect.domains' => ['company.com' => $idp->provider]]);

        return $this->authorizeQuery($this->post('/auth/email', ['email' => 'bob@company.com']), $idp->issuer);
    }

    /**
     * A user of the app's own login connecting their identity at the provider.
     *
     * @return array<string, string> its authorize request's query
     */
    private function linkWith(FakeIdp $idp): array
    {
        $bob = User::query()->create(['email' => 'bob@example.com', 'password' => Hash::make('bobs-password')]);
        $bob->markEmailAsVerified();

        return $this->authorizeQuery($this->actingAs($bob)->post($idp->provider === 'default' ? '/auth/link' : "/auth/link/{$idp->provider}"), $idp->issuer);
    }

    /** @return array<string, string> an authorize URL's query */
    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }

    #[Test]
    public function it_comes_back_to_the_page_asked_for_but_only_on_this_app(): void
    {
        $idp = new FakeIdp;

        $this->get('/private')->assertRedirect(route('login'));
        $this->answer($idp, $this->authorizeQuery($this->get('/login')))->assertRedirect(url('/private'));

        auth()->logout();
        session()->put('url.intended', 'https://evil.example/');
        $this->answer($idp, $this->authorizeQuery($this->get('/login')))->assertRedirect(url('/'));
    }

    #[Test]
    public function a_failed_silent_sign_in_comes_back_quietly_and_any_other_failure_says_why(): void
    {
        $idp = new FakeIdp;
        $silent = app(OidcClients::class)->for()->beginSignIn(route('oidc.callback'), ['prompt' => 'none']);
        parse_str((string) parse_url($silent, PHP_URL_QUERY), $query);

        $this->get('/auth/callback?'.http_build_query(['error' => 'login_required', 'state' => $query['state'], 'iss' => $idp->issuer]))
            ->assertRedirect(url('/'))->assertSessionMissing('error')->assertSessionHas('oidc.silent_failed', true);

        $this->answer($idp, $this->authorizeQuery($this->get('/login')), response: ['code' => null, 'error' => 'server_error'])
            ->assertSessionHas('error', 'The identity provider said: server_error');
    }

    #[Test]
    public function it_signs_out_locally_and_at_the_provider(): void
    {
        $idp = new FakeIdp;
        $idp->metadata = ['end_session_endpoint' => 'https://idp.example/logout'];
        $this->signIn($idp);
        $idToken = session('oidc.id_token');

        $location = (string) $this->post('/logout')->headers->get('Location');

        $this->assertGuest();
        $this->assertStringStartsWith('https://idp.example/logout?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(['id_token_hint' => $idToken, 'client_id' => FakeIdp::CLIENT_ID, 'post_logout_redirect_uri' => url('/')], $query);
        $this->assertSame(0, DB::table('sso_sessions')->count());
    }

    #[Test]
    public function it_signs_out_locally_only_from_a_provider_without_an_end_session_endpoint(): void
    {
        $this->signIn(new FakeIdp);

        $this->post('/logout')->assertRedirect(url('/'));

        $this->assertGuest();
        $this->assertSame(0, DB::table('sso_sessions')->count());
    }

    #[Test]
    public function outside_local_and_testing_it_signs_out_locally_only_from_a_cleartext_end_session_endpoint(): void
    {
        $idp = new FakeIdp;
        $idp->metadata = ['end_session_endpoint' => 'http://idp.example/logout'];
        $this->signIn($idp);
        $this->app?->detectEnvironment(fn () => 'production');
        // The CSRF check lets tests through only in testing.
        $this->withoutMiddleware(PreventRequestForgery::class);

        $this->post('/logout')->assertRedirect(url('/'));

        $this->assertGuest();
        $this->assertSame(0, DB::table('sso_sessions')->count());
    }

    #[Test]
    public function signing_in_again_replaces_only_this_sessions_row(): void
    {
        $idp = new FakeIdp;
        DB::table('sso_sessions')->insert(['sid' => 'idp-session-1', 'session_id' => 'another-local-session', 'created_at' => gmdate('Y-m-d H:i:s')]);
        $this->signIn($idp, ['auth_time' => time() - 400]);
        $this->withCookie(config('session.cookie'), session()->getId());

        $this->answer($idp, $this->authorizeQuery($this->get('/danger')), ['auth_time' => time()])->assertRedirect(url('/danger'));

        $this->assertSame(['another-local-session', session()->getId()], DB::table('sso_sessions')->orderBy('id')->pluck('session_id')->all());
    }
}
