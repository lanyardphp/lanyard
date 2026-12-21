<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\FakeIdp;
use Tests\WithLocalLogin;

// The app's own login (Fortify) beside "Sign in with SSO", with AUTH_LOCAL_LOGIN on.
uses(WithLocalLogin::class);

beforeEach(function () {
    $this->idp = new FakeIdp;
});

/** A user of the app's own login, password "a-long-password". */
function localUser(array $attributes = []): User
{
    return User::create(['name' => 'Lou Local', 'email' => 'lou@example.com', 'password' => Hash::make('a-long-password'), ...$attributes]);
}

it('gives login and logout to Fortify and moves the connector to sso/login and sso/logout', function () {
    expect(Route::getRoutes()->getByName('login')->getActionName())->toStartWith('Laravel\\Fortify\\')
        ->and(Route::getRoutes()->getByName('logout')->getActionName())->toStartWith('Laravel\\Fortify\\')
        ->and(route('oidc.login'))->toBe(url('sso/login'))
        ->and(route('oidc.logout'))->toBe(url('sso/logout'));

    $this->get('/login')->assertOk()->assertSee(route('oidc.login'))->assertSee(route('register'))->assertSee(route('password.request'));
    expect($this->get('/sso/login')->headers->get('Location'))->toStartWith(FakeIdp::ISSUER.'/oauth/authorize?');
});

it('signs a local user in with their password, not with a wrong one, and out through the connector', function () {
    $user = localUser();

    $this->post('/login', ['email' => 'lou@example.com', 'password' => 'not-the-password'])->assertSessionHasErrors('email');
    $this->assertGuest();

    $this->post('/login', ['email' => 'lou@example.com', 'password' => 'a-long-password'])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);

    $this->get('/')->assertOk()->assertSee('Lou Local')->assertSee('lou@example.com')
        ->assertSee(route('oidc.logout'))->assertDontSee($user->password);

    $this->post(route('oidc.logout'))->assertRedirect('/');
    $this->assertGuest();
});

it('sends a user with two-factor on to the challenge, which takes a code from Carbon\'s clock', function () {
    $this->travelTo('2026-11-24 12:00:00');
    $totp = $this->totpOnCarbonsClock();
    $secret = $totp->generateSecretKey();
    $user = localUser();
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['a-recovery-code'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->post('/login', ['email' => 'lou@example.com', 'password' => 'a-long-password'])->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
    $this->get(route('two-factor.login'))->assertOk()->assertSee('name="code"', false)->assertSee('name="recovery_code"', false);

    // Two minutes old: outside the window of one period either side.
    $this->post('/two-factor-challenge', ['code' => $totp->oathTotp($secret, $totp->getTimestamp() - 4)])
        ->assertRedirect(route('two-factor.login'))->assertSessionHasErrors('code');
    $this->assertGuest();

    $this->post('/two-factor-challenge', ['code' => $totp->getCurrentOtp($secret)])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('turns two-factor on from the home page, confirmed with a code', function () {
    $this->travelTo('2026-11-24 12:00:00');
    $totp = $this->totpOnCarbonsClock();
    $user = localUser();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->unix()]);

    $this->get('/')->assertSee(route('two-factor.enable'));
    $this->post(route('two-factor.enable'))->assertRedirect();
    $user->refresh();
    expect($user->two_factor_secret)->not->toBeNull()->and($user->two_factor_confirmed_at)->toBeNull();

    $this->get('/')->assertSee($user->twoFactorQrCodeSvg(), false)->assertSee(route('two-factor.confirm'));
    $this->post(route('two-factor.confirm'), ['code' => $totp->getCurrentOtp(decrypt($user->two_factor_secret))])->assertRedirect();

    expect($user->fresh()->two_factor_confirmed_at)->not->toBeNull();
    $this->get('/')->assertSee('Two-factor authentication is on')->assertSee($user->fresh()->recoveryCodes()[0])->assertSee(route('two-factor.disable'));
});

it('registers a local user, who has no sub until they connect SSO', function () {
    $this->get('/register')->assertOk();

    $this->post('/register', ['name' => 'Rae', 'email' => 'rae@example.com', 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password'])
        ->assertRedirect('/');

    $user = User::sole();
    expect($user->only('name', 'email', 'sub'))->toBe(['name' => 'Rae', 'email' => 'rae@example.com', 'sub' => null])
        ->and(Hash::check('a-long-password', $user->password))->toBeTrue();
    $this->assertAuthenticatedAs($user);
});

it('sends a reset link and resets the password with it', function () {
    Notification::fake();
    $user = localUser();

    $this->get('/forgot-password')->assertOk();
    $this->post('/forgot-password', ['email' => 'lou@example.com'])->assertSessionHas('status');

    $token = null;
    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
        $token = $notification->token;

        return true;
    });

    $this->get("/reset-password/{$token}?email=lou@example.com")->assertOk()->assertSee($token);
    $this->post('/reset-password', ['token' => $token, 'email' => 'lou@example.com', 'password' => 'a-new-long-password', 'password_confirmation' => 'a-new-long-password'])
        ->assertRedirect(route('login'));

    expect(Hash::check('a-new-long-password', $user->fresh()->password))->toBeTrue();
    $this->post('/login', ['email' => 'lou@example.com', 'password' => 'a-new-long-password'])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('refuses registration, the password login and a reset at an SSO domain', function () {
    Notification::fake();
    config(['lanyard-connect.domains' => ['company.com' => 'default']]);
    $refused = ['email' => 'company.com accounts sign in with single sign-on.'];

    $this->post('/register', ['name' => 'Bob', 'email' => 'BOB@Company.com', 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password'])
        ->assertSessionHasErrors($refused);
    expect(User::count())->toBe(0);

    // An account from before the domain was configured.
    localUser(['email' => 'bob@company.com']);

    $this->post('/login', ['email' => 'bob@company.com', 'password' => 'a-long-password'])->assertSessionHasErrors($refused);
    $this->assertGuest();

    $this->post('/forgot-password', ['email' => 'bob@company.com'])->assertSessionHasErrors($refused);
    Notification::assertNothingSent();
});

it('shows Connect to users with a password, after they confirm it', function () {
    $this->actingAs(User::factory()->create())->get('/')->assertOk()->assertDontSee(route('oidc.link'));

    $this->actingAs($user = localUser());
    $this->get('/')->assertSee(route('oidc.link'))->assertDontSee('Disconnect');

    $this->post(route('oidc.link'))->assertRedirect(route('password.confirm'));
    $this->get(route('password.confirm'))->assertOk();
    $this->post(route('password.confirm.store'), ['password' => 'a-long-password'])->assertSessionHasNoErrors();

    expect($this->post(route('oidc.link'))->headers->get('Location'))->toStartWith(FakeIdp::ISSUER.'/oauth/authorize?');

    $user->forceFill(['sub' => 'pairwise-sub-1'])->save();
    $this->get('/')->assertSee('Disconnect');
});
