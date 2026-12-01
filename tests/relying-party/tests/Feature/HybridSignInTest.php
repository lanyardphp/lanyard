<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Lanyard\Connect\SsoDomainsEloquentUserProvider;
use Lanyard\Connect\SsoDomainsPasswordBroker;
use Tests\FakeIdp;
use Tests\WithLocalLogin;

// The three hybrid setups (lanyard/connect's README) with AUTH_LOCAL_LOGIN on:
// the SSO button beside the local login, connecting a company account, and
// SSO required per email domain, with the threats at the app's level.
uses(WithLocalLogin::class);

beforeEach(function () {
    $this->idp = new FakeIdp;
});

/** A user of the app's own login, password "a-long-password". */
function passwordUser(array $attributes = []): User
{
    return User::create(['name' => 'Lou Local', 'email' => 'lou@example.com', 'password' => Hash::make('a-long-password'), ...$attributes]);
}

/** The authorize query of a redirect to the IdP. */
function toTheIdp($response): array
{
    $location = $response->headers->get('Location');
    expect($location)->toStartWith(FakeIdp::ISSUER.'/oauth/authorize?');
    parse_str(parse_url($location, PHP_URL_QUERY), $query);

    return $query;
}

/** The IdP answers the sign in it was sent with an ID token carrying these claims. */
function theIdpAnswers($test, array $query, array $claims = [])
{
    $test->idp->tokenResponse = [
        'token_type' => 'Bearer', 'access_token' => 'at', 'expires_in' => 300,
        'id_token' => $test->idp->idToken(['nonce' => $query['nonce'], ...$claims]),
    ];
    $test->idp->userinfo = ['sub' => $claims['sub'] ?? 'pairwise-sub-1', ...array_intersect_key($claims, array_flip(['email', 'email_verified', 'name']))];

    return $test->get($query['redirect_uri'].'?'.http_build_query(['code' => 'the-code', 'state' => $query['state'], 'iss' => FakeIdp::ISSUER]));
}

/** Signs a password user in through the app's own login and confirms the password, as the link routes want. */
function signInAndConfirm($test, string $email = 'lou@example.com'): void
{
    $test->post('/login', ['email' => $email, 'password' => 'a-long-password'])->assertRedirect('/');
    $test->post(route('password.confirm.store'), ['password' => 'a-long-password'])->assertSessionHasNoErrors();
}

it('puts "Sign in with SSO" beside the local login, which signs in through the IdP', function () {
    $this->get('/login')->assertOk()->assertSee('Sign in with SSO')->assertSee(route('oidc.login'));

    theIdpAnswers($this, toTheIdp($this->get(route('oidc.login'))), ['email' => 'alice@example.com', 'email_verified' => true])
        ->assertRedirect('/');

    $this->assertAuthenticatedAs(User::sole());
    expect(User::sole()->only('sub', 'password'))->toBe(['sub' => 'pairwise-sub-1', 'password' => null]);
});

it('asks for the email first: an address at an SSO domain goes straight to its IdP, any other on to the password', function () {
    config(['lanyard-connect.domains' => ['company.com' => 'default']]);

    $this->get('/login')->assertOk()
        ->assertSee('action="'.route('oidc.email').'"', false)
        ->assertDontSee('name="password"', false);

    // Another domain: back to the login, the email kept, now asking for the password.
    $this->from('/login')->post(route('oidc.email'), ['email' => 'lou@example.com'])->assertRedirect('/login');
    $this->get('/login')->assertOk()
        ->assertSee('action="'.route('login').'"', false)
        ->assertSee('value="lou@example.com"', false)
        ->assertSee('name="password"', false);

    // The SSO domain: straight to its IdP, which has to vouch for an address there.
    $query = toTheIdp($this->from('/login')->post(route('oidc.email'), ['email' => 'Bob@Company.com']));
    expect($query['login_hint'])->toBe('Bob@Company.com');
    theIdpAnswers($this, $query, ['email' => 'bob@elsewhere.example', 'email_verified' => true])->assertSessionHas('error');
    $this->assertGuest();

    $query = toTheIdp($this->from('/login')->post(route('oidc.email'), ['email' => 'bob@company.com']));
    theIdpAnswers($this, $query, ['email' => 'bob@company.com', 'email_verified' => true])->assertRedirect('/');
    $this->assertAuthenticatedAs(User::sole());
});

it('lets a local user connect their company account from their account page: a CSRF-checked POST, after confirming their password', function () {
    $lou = passwordUser();
    $this->post('/login', ['email' => 'lou@example.com', 'password' => 'a-long-password'])->assertRedirect('/');
    $this->get('/')->assertSee('action="'.route('oidc.link').'"', false)->assertSee('Connect your company account');

    // Without a recent confirmation: the password first.
    $this->post(route('oidc.link'))->assertRedirect(route('password.confirm'));
    $this->post(route('password.confirm.store'), ['password' => 'a-long-password'])->assertSessionHasNoErrors();

    // The CSRF check, which Laravel skips while running unit tests.
    $this->app->detectEnvironment(fn () => 'local');
    $this->post(route('oidc.link'))->assertStatus(419);
    $query = toTheIdp($this->post(route('oidc.link'), ['_token' => session()->token()]));
    $this->app->detectEnvironment(fn () => 'testing');

    theIdpAnswers($this, $query, ['sub' => 'pairwise-sub-7', 'email' => 'lou@example.com', 'email_verified' => true])->assertRedirect();
    $this->assertAuthenticatedAs($lou);
    expect($lou->fresh()->sub)->toBe('pairwise-sub-7');
    Auth::forgetGuards(); // the next request loads the user afresh
    $this->get('/')->assertSee('Your company account is connected')->assertSee('Disconnect your company account');

    // From now on the company account signs Lou in.
    Auth::logout();
    theIdpAnswers($this, toTheIdp($this->get(route('oidc.login'))), ['sub' => 'pairwise-sub-7'])->assertRedirect('/');
    $this->assertAuthenticatedAs($lou);
});

it('lets them disconnect it, after which that company account signs in as someone new', function () {
    $lou = passwordUser(['sub' => 'pairwise-sub-7']);
    signInAndConfirm($this);

    $this->app->detectEnvironment(fn () => 'local');
    $this->delete(route('oidc.unlink'))->assertStatus(419);
    $this->from('/')->delete(route('oidc.unlink'), ['_token' => session()->token()])->assertRedirect('/');
    $this->app->detectEnvironment(fn () => 'testing');

    expect($lou->fresh()->sub)->toBeNull();
    Auth::forgetGuards(); // the next request loads the user afresh
    $this->get('/')->assertSee('Connect your company account');

    Auth::logout();
    theIdpAnswers($this, toTheIdp($this->get(route('oidc.login'))), ['sub' => 'pairwise-sub-7'])->assertRedirect('/');
    expect(Auth::id())->not->toBe($lou->id)->and(User::count())->toBe(2);
});

// Pre-account takeover: nothing here verifies an address, so anyone can register someone else's.
it('leaves no way in to whoever registered someone else\'s address and connected their own company account, once its owner resets the password', function () {
    Notification::fake();

    // Mallory registers Vic's address and connects her own company account to it.
    $this->post('/register', ['name' => 'Vic', 'email' => 'vic@example.com', 'password' => 'mallorys-password', 'password_confirmation' => 'mallorys-password'])->assertRedirect('/');
    $this->post(route('password.confirm.store'), ['password' => 'mallorys-password'])->assertSessionHasNoErrors();
    theIdpAnswers($this, toTheIdp($this->post(route('oidc.link'))), ['sub' => 'mallorys-sub'])->assertRedirect();
    $vics = User::sole();
    expect($vics->sub)->toBe('mallorys-sub');
    $this->post(route('oidc.logout'));
    Auth::forgetGuards();
    $this->flushSession();

    // Vic finds the address taken and gets the account back by a reset link to his inbox.
    $this->post('/forgot-password', ['email' => 'vic@example.com'])->assertSessionHasNoErrors();
    $token = null;
    Notification::assertSentTo($vics, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
        $token = $notification->token;

        return true;
    });
    $this->post('/reset-password', ['token' => $token, 'email' => 'vic@example.com', 'password' => 'vics-new-password', 'password_confirmation' => 'vics-new-password'])
        ->assertSessionHasNoErrors();
    expect($vics->fresh()->sub)->toBeNull();

    // Mallory's company account signs in as someone new.
    theIdpAnswers($this, toTheIdp($this->get(route('oidc.login'))), ['sub' => 'mallorys-sub'])->assertRedirect('/');
    expect(Auth::id())->not->toBe($vics->id)->and(User::count())->toBe(2);
});

it('closes the password path where lanyard/connect says a host must: its user provider and password broker in place, and registration asking first', function () {
    expect(Auth::guard('web')->getProvider())->toBeInstanceOf(SsoDomainsEloquentUserProvider::class)
        ->and(Password::broker())->toBeInstanceOf(SsoDomainsPasswordBroker::class);

    // The app has no Fortify::authenticateUsing(). Registration asks before it validates anything else.
    config(['lanyard-connect.domains' => ['company.com' => 'default']]);
    $this->post('/register', ['email' => 'bob@company.com'])
        ->assertSessionHasErrors(['email' => 'company.com accounts sign in with single sign-on.'])
        ->assertSessionDoesntHaveErrors(['name', 'password']);
});

// Threat (a): pre-account takeover through email.
it('links no account with a password to an SSO identity carrying its address until its owner signs in and connects it', function (bool $automaticLinking) {
    config(['lanyard-connect.providers.default.link_by_verified_email' => $automaticLinking]);
    $lou = passwordUser();

    theIdpAnswers($this, toTheIdp($this->get(route('oidc.login'))), ['sub' => 'pairwise-sub-9', 'email' => 'lou@example.com', 'email_verified' => true])
        ->assertRedirect('/');

    expect(Auth::id())->not->toBe($lou->id)
        ->and($lou->fresh()->sub)->toBeNull()
        ->and(User::where('sub', 'pairwise-sub-9')->sole()->password)->toBeNull();
})->with([
    'automatic linking off, the default' => [false],
    'automatic linking on, the address verified by the IdP' => [true],
]);

// Threat (b): a domain claimed by the wrong provider.
it('refuses a sign in and a link from a provider other than the domain\'s', function () {
    // A second provider, so shadow users go by (issuer, sub) in sso_identities.
    config([
        'lanyard-connect.providers.partner' => ['issuer' => 'https://partner.example', 'client_id' => 'client-a', 'client_secret' => 'secret-p'],
        'lanyard-connect.users.subject_column' => null,
    ]);

    // Bob connected his account to the app's IdP before company.com became the partner's.
    $bob = passwordUser(['email' => 'bob@company.com']);
    signInAndConfirm($this, 'bob@company.com');
    theIdpAnswers($this, toTheIdp($this->post(route('oidc.link'))), ['sub' => 'pairwise-sub-8', 'email' => 'bob@company.com', 'email_verified' => true])
        ->assertSessionMissing('error');
    Auth::logout();
    config(['lanyard-connect.domains' => ['company.com' => 'partner']]);

    // By the email it carries: neither signed in nor anyone created.
    theIdpAnswers($this, toTheIdp($this->get(route('oidc.login'))), ['email' => 'alice@company.com', 'email_verified' => true])
        ->assertSessionHas('error', 'Sign in failed: company.com accounts sign in through their own identity provider.');
    $this->assertGuest();
    expect(User::count())->toBe(1);

    // A link carrying it: nothing linked.
    passwordUser();
    signInAndConfirm($this);
    theIdpAnswers($this, toTheIdp($this->post(route('oidc.link'))), ['sub' => 'pairwise-sub-7', 'email' => 'lou@company.com', 'email_verified' => true])
        ->assertSessionHas('error', 'Sign in failed: company.com accounts sign in through their own identity provider.');
    expect(DB::table('sso_identities')->pluck('user_id')->all())->toEqual([$bob->id]);
    Auth::logout();

    // By the stored email of the user it resolves to, whatever the token carries.
    theIdpAnswers($this, toTheIdp($this->get(route('oidc.login'))), ['sub' => 'pairwise-sub-8', 'email' => 'bob@elsewhere.example', 'email_verified' => true])
        ->assertSessionHas('error', 'Sign in failed: company.com accounts sign in through their own identity provider.');
    $this->assertGuest();
});

// Threat (c): the password path closed for an SSO domain.
it('refuses an SSO domain at the password login with two-factor on, at a reset\'s request and completion, and at registration', function () {
    Notification::fake();
    $refused = ['email' => 'company.com accounts sign in with single sign-on.'];

    // An account from before the domain was configured, with two-factor on and a reset link sent then.
    $bob = passwordUser(['email' => 'bob@company.com']);
    $bob->forceFill([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_recovery_codes' => encrypt(json_encode(['a-recovery-code'])),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $this->post('/forgot-password', ['email' => 'bob@company.com'])->assertSessionHas('status');
    $token = null;
    Notification::assertSentTo($bob, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
        $token = $notification->token;

        return true;
    });

    config(['lanyard-connect.domains' => ['Company.com' => 'default']]);

    // The right password: refused before the two-factor challenge.
    $this->post('/login', ['email' => 'bob@company.com', 'password' => 'a-long-password'])
        ->assertSessionHasErrors($refused)->assertSessionMissing('login.id');
    $this->assertGuest();

    $this->post('/forgot-password', ['email' => 'BOB@COMPANY.COM'])->assertSessionHasErrors($refused);
    Notification::assertSentTimes(ResetPassword::class, 1);

    $this->post('/reset-password', ['token' => $token, 'email' => 'bob@company.com', 'password' => 'a-new-long-password', 'password_confirmation' => 'a-new-long-password'])
        ->assertSessionHasErrors($refused);
    expect(Hash::check('a-long-password', $bob->fresh()->password))->toBeTrue();

    $this->post('/register', ['name' => 'Bea', 'email' => 'bea@Company.com', 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password'])
        ->assertSessionHasErrors($refused);
    expect(User::count())->toBe(1);
    $this->assertGuest();
});
