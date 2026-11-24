<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Lanyard\Laravel\Proof;
use Lanyard\Laravel\Proofs;
use Lanyard\Laravel\Tests\Fixtures\BreezeAuth;
use Lanyard\Laravel\Tests\Fixtures\Staff;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;
use Lanyard\Models\Client;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;
use Laravel\Fortify\Features;
use Laravel\Fortify\FortifyServiceProvider;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Passkey;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use PragmaRX\Google2FA\Google2FA;

/**
 * A host with a second user table (Staff) behind a provider, guard and
 * password broker of its own, with Fortify on that guard while Lanyard's
 * stays web. Its people's IDs are the web people's too, so the events that
 * name no guard (Fortify's, laravel/passkeys', any broker's PasswordReset)
 * are only Lanyard's when their user is the web provider's own: a staff
 * member proves nothing for the web person with their ID, and their
 * credential changes are reported about nobody.
 */
final class OtherGuardsPeopleTest extends TestCase
{
    use SignsIn;

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), FortifyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.providers.staff', ['driver' => 'eloquent', 'model' => Staff::class]);
        $app['config']->set('auth.guards.staff', ['driver' => 'session', 'provider' => 'staff']);
        $app['config']->set('auth.passwords.staff', ['provider' => 'staff', 'table' => 'password_reset_tokens', 'expire' => 60, 'throttle' => 0]);
        $app['config']->set('fortify.guard', 'staff');
        $app['config']->set('fortify.passwords', 'staff');
        $app['config']->set('fortify.views', false);
        $app['config']->set('fortify.features', [Features::resetPasswords(), Features::updatePasswords(), Features::twoFactorAuthentication(['confirm' => false])]);
        $app['config']->set('lanyard-laravel.levels', ['aal1' => 'password.confirm', 'aal2' => 'code.confirm']);
        $app->instance(ResetsUserPasswords::class, new class implements ResetsUserPasswords
        {
            /** @param  array<string, mixed>  $input */
            public function reset(mixed $user, array $input): void
            {
                $user->forceFill(['password' => $input['password']])->save();
            }
        });
        $app->instance(UpdatesUserPasswords::class, new class implements UpdatesUserPasswords
        {
            /** @param  array<string, mixed>  $input */
            public function update(mixed $user, array $input): void
            {
                $user->forceFill(['password' => $input['password']])->save();
            }
        });
    }

    /** Fortify has /login and /reset-password, for staff; the web people sign in on /web/login. */
    protected function defineWebRoutes($router): void
    {
        $router->get('/dashboard', fn () => 'dashboard')->middleware('auth');
        $router->post('/web/login', [BreezeAuth::class, 'login'])->middleware('guest');
        $router->get('/confirm-password', fn () => 'the confirm form')->middleware('auth')->name('password.confirm');
        $router->get('/confirm-with-code', fn () => 'the code form')->middleware('auth')->name('code.confirm');
        // laravel/passkeys' confirmation on the staff guard, as PasskeysAuth::confirm() has it on web's.
        $router->post('/staff/passkeys/confirm', function (Request $request) {
            PasskeyVerified::dispatch(Staff::query()->whereKey($request->input('id'))->firstOrFail(), new Passkey);
            $request->session()->passwordConfirmed();

            return 'confirmed';
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Staff::createTable();
    }

    public function test_another_guards_fortify_code_proves_nothing_for_the_web_person_with_their_id(): void
    {
        $ada = User::fixture('Ada');
        $grace = User::fixture('Grace');
        $this->staff('one@staff.test', $ada);
        [$staff, $secret] = $this->staff('two@staff.test', $grace);
        $this->assertSame($grace->getKey(), $staff->getKey());
        $app = $this->registerApp('payroll');
        $this->post('/web/login', ['email' => $grace->email, 'password' => 'password'])->assertRedirect('/dashboard');

        $this->postJson('/login', ['email' => $staff->email, 'password' => 'staff-password'])->assertOk()->assertJson(['two_factor' => true]);
        $this->postJson('/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertNoContent();

        $this->assertTrue(Auth::guard('web')->user()?->is($grace));
        $this->assertNull($this->hostSession()->proofs);
        $this->assertSame(['step_up' => '/confirm-with-code'], $this->authorizeAt($app, '&acr_values=aal2'));
        $this->assertSame(['aal1', ['pwd']], $this->acrAndAmrAt($app));
    }

    public function test_proofs_for_another_providers_user_with_the_same_id_land_nowhere(): void
    {
        $ada = User::fixture('Ada');
        [$staff] = $this->staff('one@staff.test', $ada);
        $this->post('/web/login', ['email' => $ada->email, 'password' => 'password'])->assertRedirect('/dashboard');

        app(Proofs::class)->record($staff, Proof::oneTimeCode());
        app(Proofs::class)->recordInsteadOfPassword($staff, Proof::passkey(deviceBound: true));
        PasskeyVerified::dispatch($staff, (new Passkey)->forceFill(['credential' => ['backupEligible' => false]]));

        $this->assertNull($this->hostSession()->proofs);

        app(Proofs::class)->record($ada, Proof::oneTimeCode());

        $this->assertNotNull($this->hostSession()->proofs, 'The web person\'s own proof still lands.');
    }

    /** The confirmation is session-wide, so another guard's passkey must not count as this browser's person's password either. */
    public function test_another_guards_passkey_confirmation_isnt_counted_as_the_web_persons_password(): void
    {
        $ada = User::fixture('Ada');
        [$staff] = $this->staff('one@staff.test', $ada);
        $this->post('/web/login', ['email' => $ada->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $signedInAt = now()->getTimestamp();

        $this->travel(10)->minutes();
        $this->post('/staff/passkeys/confirm', ['id' => $staff->getKey()])->assertOk();
        $this->get('/dashboard')->assertOk();

        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
        $this->assertNull($this->hostSession()->proofs);
    }

    public function test_another_providers_password_check_isnt_counted_for_the_web_persons_later_sign_in(): void
    {
        $ada = User::fixture('Ada');
        [$staff] = $this->staff('one@staff.test', $ada);

        app(Proofs::class)->passwordChecked($staff);
        $this->travel(10)->minutes();
        $this->post('/web/login', ['email' => $ada->email, 'password' => 'password'])->assertRedirect('/dashboard');

        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at);
    }

    public function test_another_providers_credential_changes_are_reported_about_nobody(): void
    {
        $ada = User::fixture('Ada');
        $grace = User::fixture('Grace');
        $this->staff('one@staff.test', $ada);
        [$staff] = $this->staff('two@staff.test', $grace);
        $this->streamedAppFor($grace);

        $broker = Password::broker('staff');
        $this->assertInstanceOf(PasswordBroker::class, $broker);
        $this->postJson('/reset-password', [
            'token' => $broker->createToken($staff), 'email' => $staff->email,
            'password' => 'a-new-password', 'password_confirmation' => 'a-new-password',
        ])->assertOk();
        $this->actingAs($staff, 'staff')->putJson('/user/password', ['password' => 'a-newer-password', 'password_confirmation' => 'a-newer-password'])->assertOk();
        app(DisableTwoFactorAuthentication::class)($staff);
        app(EnableTwoFactorAuthentication::class)($staff);
        $passkey = (new Passkey)->forceFill(['credential' => ['transports' => ['internal']]]);
        PasskeyRegistered::dispatch($staff, $passkey);
        PasskeyDeleted::dispatch($staff, $passkey);

        $this->assertSame([], $this->credentialChanges());

        event(new PasswordReset($grace));
        PasskeyDeleted::dispatch($grace, $passkey);

        $this->assertSame([['password', 'update'], ['fido2-platform', 'delete']], $this->credentialChanges(), 'The web person\'s own changes are still reported.');
    }

    /**
     * A staff member with Fortify's two-factor on, and its secret. Given the
     * web person's ID outright: on PostgreSQL and MySQL a table's IDs don't
     * restart with each test.
     *
     * @return array{Staff, string}
     */
    private function staff(string $email, User $sameIdAs): array
    {
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $staff = Staff::query()->create([
            'id' => $sameIdAs->getKey(),
            'email' => $email,
            'password' => 'staff-password',
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt('[]'),
        ]);

        return [$staff, $secret];
    }

    /** @return array{string, mixed} the ID token's acr and amr for a plain authorize request */
    private function acrAndAmrAt(Client $client): array
    {
        $claims = $this->authorizeAt($client);

        return [$claims['acr'] ?? null, $claims['amr'] ?? null];
    }

    /** @return array<string, mixed> the ID token's claims, or the step-up the request was sent to */
    private function authorizeAt(Client $client, string $extra = ''): array
    {
        $location = (string) $this->get($this->authorizeUrl($client).$extra)->assertRedirect()->headers->get('Location');

        if (! str_starts_with($location, $client->redirect_uris[0])) {
            return ['step_up' => parse_url($location, PHP_URL_PATH)];
        }

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $tokens = $this->post(route('lanyard.token'), [
            'grant_type' => 'authorization_code',
            'code' => $query['code'] ?? '',
            'redirect_uri' => $client->redirect_uris[0],
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
            'code_verifier' => self::VERIFIER,
        ])->assertOk();
        $token = (new Parser(new JoseEncoder))->parse($tokens->json('id_token') ?: $this->fail('No ID token.'));
        $this->assertInstanceOf(UnencryptedToken::class, $token);

        return $token->claims()->all();
    }
}
