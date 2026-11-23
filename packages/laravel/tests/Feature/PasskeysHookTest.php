<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Lanyard\Assurance\AssuranceRequirement;
use Lanyard\Assurance\AuthenticationContext;
use Lanyard\Contracts\Assurance;
use Lanyard\Laravel\Hooks\OptionalPeers;
use Lanyard\Laravel\Hooks\PasskeyVerified;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Passkey;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * laravel/passkeys' sign in and confirmation, in their order: the hook
 * records the passkey in the password's place, hwk for a key that reports it
 * can't be synced and swk for any other, so a passkey sign in is aal2 with no
 * password, and a passkey confirmation counts no password either, though
 * the package marks the password confirmed. With laravel/passkeys taken for
 * not installed, or the hook turned off, no hook listens.
 */
final class PasskeysHookTest extends TestCase
{
    use SignsIn;

    /** Times are compared to the second: a request that crosses one mustn't fail the test. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('lanyard-laravel.levels', ['aal1' => 'password.confirm', 'aal2' => 'password.confirm']);
    }

    /** @param  Application  $app */
    protected function withoutPasskeysInstalled($app): void
    {
        $app->instance(OptionalPeers::class, new class extends OptionalPeers
        {
            public function installed(string $class): bool
            {
                return ! str_starts_with($class, 'Laravel\\Passkeys\\');
            }
        });
    }

    /** @param  Application  $app */
    protected function withThePasskeysHookOff($app): void
    {
        $app['config']->set('lanyard-laravel.hooks.passkeys', false);
    }

    public function test_a_passkey_sign_in_is_the_passkey_and_no_password(): void
    {
        $this->post('/passkeys/login', ['email' => User::fixture()->email, 'backup_eligible' => true])->assertRedirect('/dashboard');

        $this->assertEquals(new AuthenticationContext('aal2', ['swk', 'mfa'], now()->getTimestamp()), $this->context());
        $this->assertNull($this->hostSession()->password_verified_at);
    }

    public function test_a_key_that_cant_be_synced_is_hwk(): void
    {
        $this->post('/passkeys/login', ['email' => User::fixture()->email, 'backup_eligible' => false])->assertRedirect('/dashboard');

        $this->assertSame(['hwk', 'mfa'], $this->context()->amr);
    }

    public function test_a_key_that_didnt_say_is_swk(): void
    {
        $this->post('/passkeys/login', ['email' => User::fixture()->email])->assertRedirect('/dashboard');

        $this->assertSame(['swk', 'mfa'], $this->context()->amr);
    }

    public function test_a_passkey_confirmation_is_the_passkey_and_no_password(): void
    {
        $this->signIn(User::fixture());
        $signedInAt = now()->getTimestamp();
        $this->travel(5)->minutes();

        $this->post('/passkeys/confirm', ['backup_eligible' => false])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk();

        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
        $this->assertEquals(new AuthenticationContext('aal2', ['hwk', 'mfa'], now()->getTimestamp()), $this->context(new AssuranceRequirement('aal1', now()->getTimestamp() - 60)));
    }

    /**
     * The confirmation after it is the password again: only the passkey's own
     * is no password. (The package writes Laravel's clock, the host's confirm
     * PHP's, so the two values differ once the test's clock has moved.)
     */
    public function test_a_password_confirmation_after_a_passkey_one_counts(): void
    {
        $this->signIn(User::fixture());
        $this->travel(5)->minutes();
        $this->post('/passkeys/confirm')->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk();
        $this->travel(5)->minutes();

        $this->post('/confirm-password', ['password' => 'password'])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk();

        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at);
    }

    #[DefineEnvironment('withoutPasskeysInstalled')]
    public function test_without_laravel_passkeys_installed_no_hook_listens(): void
    {
        $this->assertFalse(app(Dispatcher::class)->hasListeners(PasskeyVerified::EVENT));

        $this->post('/passkeys/login', ['email' => User::fixture()->email])->assertRedirect('/dashboard');

        $this->assertNull($this->hostSession()->proofs);
    }

    #[DefineEnvironment('withThePasskeysHookOff')]
    public function test_with_the_hook_off_no_hook_listens(): void
    {
        $this->assertFalse(app(Dispatcher::class)->hasListeners(PasskeyVerified::EVENT));
    }

    /** @return array<string, array{array<string, mixed>, string}> a stored credential, and the CAEP credential type it is */
    public static function storedKeys(): array
    {
        return [
            'built in' => [['transports' => ['hybrid', 'internal']], 'fido2-platform'],
            'a security key' => [['transports' => ['usb', 'nfc']], 'fido2-roaming'],
            'one that named no transport' => [[], 'fido2-roaming'],
        ];
    }

    /**
     * As the package's StorePasskey and DeletePasskey dispatch them, past the
     * WebAuthn ceremony a test can't perform.
     *
     * @param  array<string, mixed>  $credential
     */
    #[DataProvider('storedKeys')]
    public function test_a_passkey_registered_is_a_create_and_one_deleted_a_delete(array $credential, string $credentialType): void
    {
        $user = User::fixture();
        $this->streamedAppFor($user);
        $passkey = (new Passkey)->forceFill(['credential' => $credential]);

        PasskeyRegistered::dispatch($user, $passkey);
        PasskeyDeleted::dispatch($user, $passkey);

        $this->assertSame([[$credentialType, 'create'], [$credentialType, 'delete']], $this->credentialChanges());
    }

    #[DefineEnvironment('withoutPasskeysInstalled')]
    public function test_without_laravel_passkeys_installed_no_credential_hook_listens(): void
    {
        $this->assertFalse(app(Dispatcher::class)->hasListeners(PasskeyVerified::REGISTERED));
        $this->assertFalse(app(Dispatcher::class)->hasListeners(PasskeyVerified::DELETED));
    }

    /** Turning off the sign-in hook loses no credential change (assumed choice B-7). */
    #[DefineEnvironment('withThePasskeysHookOff')]
    public function test_with_the_hook_off_credential_changes_are_still_reported(): void
    {
        $this->assertTrue(app(Dispatcher::class)->hasListeners(PasskeyVerified::REGISTERED));
        $this->assertTrue(app(Dispatcher::class)->hasListeners(PasskeyVerified::DELETED));
    }

    private function context(?AssuranceRequirement $requirement = null): AuthenticationContext
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session']->driver());

        return app(Assurance::class)->context($request, $requirement ?? new AssuranceRequirement('aal1', null));
    }
}
