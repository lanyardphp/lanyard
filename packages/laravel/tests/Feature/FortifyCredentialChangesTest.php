<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Lanyard\Laravel\Hooks\FortifyTwoFactor;
use Lanyard\Laravel\Hooks\OptionalPeers;
use Lanyard\Laravel\Tests\Fixtures\TwoFactorUser;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;
use Laravel\Fortify\Features;
use Laravel\Fortify\FortifyServiceProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PragmaRX\Google2FA\Google2FA;

/**
 * laravel/fortify's credential changes reach an app with a stream as CAEP
 * credential-change: its password update, two-factor turned on (once the
 * code works: on its confirmation when Fortify asks for one, else when
 * enabled) and turned off. With Fortify taken for not installed, nothing
 * listens; with its sign-in hook turned off, they're still reported.
 */
final class FortifyCredentialChangesTest extends TestCase
{
    use SignsIn;

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), FortifyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.providers.users.model', TwoFactorUser::class);
        $app['config']->set('fortify.views', false);
        $app['config']->set('fortify.features', [Features::updatePasswords(), Features::twoFactorAuthentication(['confirm' => false])]);
        $app->instance(UpdatesUserPasswords::class, new class implements UpdatesUserPasswords
        {
            /** @param  array<string, mixed>  $input */
            public function update(User $user, array $input): void
            {
                $user->forceFill(['password' => $input['password']])->save();
            }
        });
    }

    /** @param  Application  $app */
    protected function withoutFortifyInstalled($app): void
    {
        $app->instance(OptionalPeers::class, new class extends OptionalPeers
        {
            public function installed(string $class): bool
            {
                return ! str_starts_with($class, 'Laravel\\Fortify\\');
            }
        });
    }

    /** @param  Application  $app */
    protected function withTheFortifyHookOff($app): void
    {
        $app['config']->set('lanyard-laravel.hooks.fortify', false);
    }

    /** @return list<string> */
    public static function credentialEvents(): array
    {
        return [FortifyTwoFactor::PASSWORD_UPDATED, FortifyTwoFactor::FACTOR_ENABLED, FortifyTwoFactor::FACTOR_CONFIRMED, FortifyTwoFactor::FACTOR_DISABLED];
    }

    public function test_fortifys_password_update_is_a_password_update(): void
    {
        $user = TwoFactorUser::fixture();
        $this->streamedAppFor($user);
        $this->signIn($user);

        $this->putJson('/user/password', ['password' => 'a-new-password', 'password_confirmation' => 'a-new-password'])->assertOk();

        $this->assertSame([['password', 'update']], $this->credentialChanges());
    }

    public function test_without_confirmation_two_factor_enabled_is_an_app_created_and_disabled_an_app_deleted(): void
    {
        $user = TwoFactorUser::fixture();
        $this->streamedAppFor($user);

        app(EnableTwoFactorAuthentication::class)($user);
        app(DisableTwoFactorAuthentication::class)($user);

        $this->assertSame([['app', 'create'], ['app', 'delete']], $this->credentialChanges());
    }

    public function test_with_confirmation_two_factor_is_an_app_created_once_confirmed_not_when_enabled(): void
    {
        Features::twoFactorAuthentication(['confirm' => true]);
        $user = TwoFactorUser::fixture();
        $this->streamedAppFor($user);

        app(EnableTwoFactorAuthentication::class)($user);
        $this->assertSame([], $this->credentialChanges(), 'Enabled, the code doesn\'t work yet.');

        app(ConfirmTwoFactorAuthentication::class)($user, (new Google2FA)->getCurrentOtp(decrypt((string) $user->getAttribute('two_factor_secret'))));
        app(DisableTwoFactorAuthentication::class)($user);

        $this->assertSame([['app', 'create'], ['app', 'delete']], $this->credentialChanges());
    }

    #[DefineEnvironment('withoutFortifyInstalled')]
    public function test_without_fortify_installed_no_credential_hook_listens(): void
    {
        foreach (self::credentialEvents() as $event) {
            $this->assertFalse(app(Dispatcher::class)->hasListeners($event), $event);
        }
    }

    /** Turning off the sign-in hook loses no credential change (assumed choice B-7). */
    #[DefineEnvironment('withTheFortifyHookOff')]
    public function test_with_the_sign_in_hook_off_credential_changes_are_still_reported(): void
    {
        foreach (self::credentialEvents() as $event) {
            $this->assertTrue(app(Dispatcher::class)->hasListeners($event), $event);
        }
    }
}
