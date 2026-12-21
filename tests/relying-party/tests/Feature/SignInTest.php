<?php

use App\Models\User;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Lanyard\Connect\Http\Controllers\SignInController;
use Lanyard\Connect\OidcClient;
use Tests\FakeIdp;

beforeEach(function () {
    $this->idp = new FakeIdp;
});

/** Follow /login (or any redirect to the IdP) and return the authorize query. */
function authorizeQuery($response): array
{
    $location = $response->headers->get('Location');
    expect($location)->toStartWith(FakeIdp::ISSUER.'/oauth/authorize?');
    parse_str(parse_url($location, PHP_URL_QUERY), $query);

    return $query;
}

/** @param  array<string, string|null>  $response  merged over the authorization response; null leaves one out */
function answerCallback($test, array $query, array $claims = [], array $response = [])
{
    $test->idp->tokenResponse = [
        'token_type' => 'Bearer', 'access_token' => 'at', 'expires_in' => 300,
        'id_token' => $test->idp->idToken(['nonce' => $query['nonce'], ...$claims]),
    ];

    return $test->get('/auth/callback?'.http_build_query(['code' => 'the-code', 'state' => $query['state'], 'iss' => FakeIdp::ISSUER, ...$response]));
}

it('signs in through the IdP with PKCE and keeps only the sub', function () {
    $query = authorizeQuery($this->get('/login'));

    expect($query)->toMatchArray([
        'response_type' => 'code',
        'client_id' => FakeIdp::CLIENT_ID,
        'redirect_uri' => route('oidc.callback'),
        'scope' => 'openid email profile',
        'code_challenge_method' => 'S256',
    ])->and(strlen($query['state']))->toBeGreaterThan(30)
        ->and(strlen($query['nonce']))->toBeGreaterThan(30);

    answerCallback($this, $query)->assertRedirect(route('home'));

    $this->assertAuthenticated();
    $sent = $this->idp->tokenRequests[0];
    expect(OidcClient::base64url(hash('sha256', $sent['code_verifier'], true)))->toBe($query['code_challenge'])
        ->and($this->idp->userinfoTokens)->toBe(['at'])
        ->and(Schema::getColumnListing('users'))->toBe(['id', 'sub', 'created_at', 'updated_at'])
        ->and(User::sole()->sub)->toBe('pairwise-sub-1')
        ->and(auth()->user()->email)->toBe('alice@example.com')
        ->and(auth()->user()->name)->toBe('Alice')
        ->and(DB::table('sso_sessions')->sole()->sid)->toBe('idp-session-1');

    $this->get('/')->assertOk()->assertSee('Alice')->assertSee('aal2');
});

it('authenticates at the token endpoint with HTTP Basic, never with the secret in the body (RFC 6749 2.3.1)', function () {
    config(['lanyard-connect.providers.default.client_secret' => 'se/cr+et %']);
    $basic = 'Basic '.base64_encode('client-a:se%2Fcr%2Bet+%25');

    answerCallback($this, authorizeQuery($this->get('/login')))->assertRedirect(route('home'));
    app(OidcClient::class)->clientToken();

    expect($this->idp->tokenAuthorizations)->toBe([$basic, $basic])
        ->and($this->idp->tokenRequests[0])->not->toHaveKey('client_secret')->not->toHaveKey('client_id')
        ->and($this->idp->tokenRequests[1])->not->toHaveKey('client_secret')->not->toHaveKey('client_id');
});

it('shows who is signed in when the ID token has no auth_time, which only max_age asks for (OIDC Core 2)', function () {
    answerCallback($this, authorizeQuery($this->get('/login')), ['auth_time' => null])->assertRedirect(route('home'));

    $this->get('/')->assertOk()->assertSee('Alice')->assertSee('Sign out');
});

it('treats a name or email claim that is not text as missing', function () {
    $this->idp->userinfo = [...$this->idp->userinfo, 'name' => ['Alice'], 'email' => 42];

    answerCallback($this, authorizeQuery($this->get('/login')))->assertRedirect(route('home'));

    expect(auth()->user()->name)->toBeNull()
        ->and(auth()->user()->email)->toBeNull();

    $this->get('/')->assertOk();
});

it('refuses a callback whose state it never issued, or issued and used already', function () {
    $query = authorizeQuery($this->get('/login'));

    answerCallback($this, [...$query, 'state' => 'forged'])->assertRedirect(route('home'));
    $this->assertGuest();

    answerCallback($this, $query);
    $this->assertAuthenticated();
    auth()->logout();

    answerCallback($this, $query)->assertRedirect(route('home'))->assertSessionHas('error');
    $this->assertGuest();
});

it('refuses a callback whose ID token fails validation', function () {
    $query = authorizeQuery($this->get('/login'));

    answerCallback($this, $query, ['aud' => 'client-b'])->assertSessionHas('error');

    $this->assertGuest();
    expect(User::count())->toBe(0);
});

it('refuses an authorization response from another issuer, before redeeming its code (RFC 9207)', function () {
    answerCallback($this, authorizeQuery($this->get('/login')), response: ['iss' => 'https://idp.example.evil'])
        ->assertRedirect(route('home'))->assertSessionHas('error');

    $this->assertGuest();
    expect($this->idp->tokenRequests)->toBe([]);
});

it('refuses an authorization response without iss when the provider says it sends one', function () {
    answerCallback($this, authorizeQuery($this->get('/login')), response: ['iss' => null])->assertSessionHas('error');

    $this->assertGuest();
    expect($this->idp->tokenRequests)->toBe([]);
});

it('does not take an error from another issuer, or without iss, for a failed silent sign in, and stops trying', function () {
    foreach (['https://idp.example.evil', null] as $iss) {
        $query = authorizeQuery($this->get('/'));

        $this->get('/auth/callback?'.http_build_query(['error' => 'login_required', 'state' => $query['state'], 'iss' => $iss]))
            ->assertRedirect(route('home'))->assertSessionHas('error', 'Sign in failed: the answer did not come from the identity provider.');

        // Not back to the IdP: one that answers wrongly every time would keep the browser going back and forth.
        $this->get('/')->assertOk();
        session()->forget('oidc.silent_failed');
    }
});

it('takes a response without iss from a provider that does not say it sends one, but never a wrong one', function () {
    $this->idp->advertisesIss = false;

    answerCallback($this, authorizeQuery($this->get('/login')), response: ['iss' => 'https://idp.example.evil'])->assertSessionHas('error');
    $this->assertGuest();

    answerCallback($this, authorizeQuery($this->get('/login')), response: ['iss' => null])->assertRedirect(route('home'));
    $this->assertAuthenticated();
});

it('reads name and email from userinfo at sign in, the claims the scopes ask for coming from there (OIDC Core 5.4)', function () {
    $this->idp->userinfo = [...$this->idp->userinfo, 'name' => 'Alice From Userinfo'];

    answerCallback($this, authorizeQuery($this->get('/login')))->assertRedirect(route('home'));

    expect(auth()->user()->name)->toBe('Alice From Userinfo')
        ->and(auth()->user()->email)->toBe('alice@example.com');
});

it('refuses userinfo about anyone but the subject of the ID token (OIDC Core 5.3.2)', function () {
    $this->idp->userinfo = [...$this->idp->userinfo, 'sub' => 'someone-else'];

    answerCallback($this, authorizeQuery($this->get('/login')))->assertSessionHas('error');

    $this->assertGuest();
    expect(User::count())->toBe(0);
});

it('refuses a sign in whose access token userinfo does not take', function () {
    $this->idp->userinfoStatus = 401;

    answerCallback($this, authorizeQuery($this->get('/login')))->assertSessionHas('error');

    $this->assertGuest();
});

it('signs in with the ID token\'s claims when userinfo answers 429, rather than refusing the sign in', function () {
    $this->idp->userinfoStatus = 429;

    answerCallback($this, authorizeQuery($this->get('/login')), ['name' => 'Alice From The ID Token'])->assertRedirect(route('home'));

    $this->assertAuthenticated();
    expect(auth()->user()->name)->toBe('Alice From The ID Token')
        ->and(auth()->user()->email)->toBeNull();
});

it('says sign in is unavailable when the discovery document names another issuer, instead of failing with a 500', function () {
    config(['lanyard-connect.providers.default.issuer' => 'https://other.example']);
    Http::fake(['https://other.example/*' => Http::response(['issuer' => 'https://evil.example'])]);

    $this->get('/login')->assertStatus(502)->assertSee('The discovery document names a different issuer.');
    $this->get('/')->assertStatus(502)->assertSee('The discovery document names a different issuer.');
    expect(collect(Http::recorded())->map(fn (array $pair) => $pair[0]->url())->all())
        ->each->toStartWith('https://other.example/.well-known/');
});

it('refuses an ID token without a session ID', function () {
    answerCallback($this, authorizeQuery($this->get('/login')), ['sid' => null])->assertSessionHas('error');

    $this->assertGuest();
});

it('tries a silent sign in first, and shows the button when there is no IdP session', function () {
    $query = authorizeQuery($this->get('/'));
    expect($query['prompt'])->toBe('none');

    $this->get('/auth/callback?'.http_build_query(['error' => 'login_required', 'state' => $query['state'], 'iss' => FakeIdp::ISSUER]))
        ->assertRedirect(route('home'));

    $this->get('/')->assertOk()->assertSee('Sign in');
    $this->assertGuest();
});

it('shows guests the home page with the button while the IdP cannot be reached', function () {
    Http::swap(new Factory);
    Http::fake(['*' => Http::failedConnection()]);

    $this->get('/')->assertOk()->assertSee('Sign in');
    $this->assertGuest();
});

it('shows guests the home page with the button while the IdP answers with an error', function () {
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('down', 503)]);

    $this->get('/')->assertOk()->assertSee('Sign in');
    $this->assertGuest();
});

it('stops signing in silently once a sign in the IdP answered failed, so an IdP answering wrongly cannot keep the browser in a loop', function (array $claims, array $response) {
    answerCallback($this, authorizeQuery($this->get('/')), $claims, $response)
        ->assertRedirect(route('home'))->assertSessionHas('error');

    $this->get('/')->assertOk()->assertSee('Sign in');
    $this->assertGuest();
})->with([
    'with an ID token that fails validation' => [['nonce' => 'other-nonce'], []],
    'with an ID token without a session ID' => [['sid' => null], []],
    'with an error that is not about the IdP session' => [[], ['code' => null, 'error' => 'server_error']],
]);

it('signs in silently when the IdP has a session', function () {
    answerCallback($this, authorizeQuery($this->get('/')))->assertRedirect(route('home'));

    $this->assertAuthenticated();
});

it('sends a stale session to the IdP with max_age before the danger zone', function () {
    answerCallback($this, authorizeQuery($this->get('/login')), ['auth_time' => time() - 400]);

    $query = authorizeQuery($this->get('/danger-zone'));
    expect($query['max_age'])->toBe('300');

    // The IdP ignored max_age: refused, and still no danger zone.
    answerCallback($this, $query, ['auth_time' => time() - 400])->assertSessionHas('error');
    authorizeQuery($this->get('/danger-zone'));
});

it('lets a freshly verified session into the danger zone', function () {
    answerCallback($this, authorizeQuery($this->get('/login')), ['auth_time' => time() - 400]);

    $query = authorizeQuery($this->get('/danger-zone'));
    answerCallback($this, $query, ['auth_time' => time() - 5])->assertRedirect(route('danger-zone'));

    $this->get('/danger-zone')->assertOk()->assertSee('Danger zone');
});

it('logs out locally and at the IdP', function () {
    answerCallback($this, authorizeQuery($this->get('/login')));
    $idToken = session('oidc.id_token');

    $location = $this->post('/logout')->headers->get('Location');

    $this->assertGuest();
    expect($location)->toStartWith(FakeIdp::ISSUER.'/oauth/logout?');
    parse_str(parse_url($location, PHP_URL_QUERY), $query);
    expect($query)->toMatchArray([
        'id_token_hint' => $idToken,
        'client_id' => FakeIdp::CLIENT_ID,
        'post_logout_redirect_uri' => route('home'),
    ])->and(DB::table('sso_sessions')->count())->toBe(0);
});

it('leaves the app\'s own login out unless AUTH_LOCAL_LOGIN is on: no Fortify route, and the connector keeps login and logout', function () {
    $fortify = array_filter(Route::getRoutes()->getRoutes(), fn ($route) => str_starts_with($route->getActionName(), 'Laravel\\Fortify\\'));

    expect($fortify)->toBe([])
        ->and(Route::getRoutes()->getByName('login')->getActionName())->toBe(SignInController::class.'@redirect')
        ->and(Route::getRoutes()->getByName('logout')->getActionName())->toBe(SignInController::class.'@logout')
        ->and(Route::has('oidc.login'))->toBeFalse()
        ->and(Route::has('oidc.logout'))->toBeFalse()
        ->and(Schema::getColumnListing('users'))->toBe(['id', 'sub', 'created_at', 'updated_at'])
        ->and(Schema::hasTable('password_reset_tokens'))->toBeFalse();
});
