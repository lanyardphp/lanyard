<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Lanyard\Assurance\AssuranceRequirement;
use Lanyard\Assurance\AuthenticationContext;
use Lanyard\Contracts\Assurance;
use Lanyard\Laravel\Hooks\FortifyTwoFactor;
use Lanyard\Laravel\Hooks\OptionalPeers;
use Lanyard\Laravel\Tests\Fixtures\TwoFactorUser;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Features;
use Laravel\Fortify\FortifyServiceProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;

/**
 * laravel/fortify's own two-factor sign in, through its routes: the
 * password, then the code (or a recovery code) on its challenge, which
 * fires ValidTwoFactorAuthenticationCodeProvided before the guard's Login.
 * The hook records the code for that sign in, so the session is aal2 where
 * the host declares it; with Fortify taken for not installed, or the hook
 * turned off, no hook listens and the session is the password's alone.
 */
final class FortifyHookTest extends TestCase
{
    use SignsIn;

    private const string RECOVERY_CODE = 'a-recovery-code-of-the-persons';

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), FortifyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.providers.users.model', TwoFactorUser::class);
        $app['config']->set('fortify.views', false);
        $app['config']->set('fortify.features', [Features::twoFactorAuthentication(['confirm' => false])]);
        $app['config']->set('lanyard-laravel.levels', ['aal1' => 'password.confirm', 'aal2' => 'password.confirm']);
    }

    /** Fortify's routes, and none of Breeze's in their place. */
    protected function defineWebRoutes($router): void
    {
        $router->get('/confirm-password', fn () => 'the confirm form')->middleware('auth')->name('password.confirm');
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

    /** @return iterable<string, array{string}> */
    public static function secondFactors(): iterable
    {
        yield 'a code' => ['code'];
        yield 'a recovery code' => ['recovery_code'];
    }

    #[DataProvider('secondFactors')]
    public function test_fortifys_two_factor_sign_in_records_a_code(string $field): void
    {
        $this->signInWithFortify($field);

        $context = app(Assurance::class)->context($this->request(), new AssuranceRequirement('aal1', null));
        $this->assertSame('aal2', $context->acr);
        $this->assertSame(['pwd', 'otp', 'mfa'], $context->amr);
        $this->assertTrue(app(Dispatcher::class)->hasListeners(FortifyTwoFactor::EVENT));
    }

    /** The challenge comes in a later request than the password, as late as the person likes. */
    public function test_the_password_counts_from_when_fortify_checked_it_not_from_when_the_code_came(): void
    {
        $this->freezeSecond();
        $passwordCheckedAt = now()->getTimestamp();

        $this->signInWithFortify('code', minutesBeforeTheCode: 100);

        $this->assertEquals($passwordCheckedAt, $this->hostSession()->password_verified_at);
        $this->assertEquals(new AuthenticationContext('aal2', ['pwd', 'otp', 'mfa'], $passwordCheckedAt), app(Assurance::class)->context($this->request(), new AssuranceRequirement('aal1', null)));
        $this->assertFalse(app(Assurance::class)->meets($this->request(), new AssuranceRequirement('aal2', now()->getTimestamp() - 60)), 'aal2 within a minute asks for the password again.');
    }

    #[DefineEnvironment('withoutFortifyInstalled')]
    public function test_without_fortify_installed_no_hook_listens(): void
    {
        $this->signInWithFortify('code');

        $this->assertSame('aal1', app(Assurance::class)->context($this->request(), new AssuranceRequirement('aal1', null))->acr);
        $this->assertFalse(app(Dispatcher::class)->hasListeners(FortifyTwoFactor::EVENT));
        $this->assertFalse(app(Dispatcher::class)->hasListeners(FortifyTwoFactor::PASSWORD_CHECKED));
    }

    #[DefineEnvironment('withTheFortifyHookOff')]
    public function test_with_the_hook_off_no_hook_listens(): void
    {
        $this->signInWithFortify('code');

        $this->assertSame('aal1', app(Assurance::class)->context($this->request(), new AssuranceRequirement('aal1', null))->acr);
        $this->assertFalse(app(Dispatcher::class)->hasListeners(FortifyTwoFactor::EVENT));
        $this->assertFalse(app(Dispatcher::class)->hasListeners(FortifyTwoFactor::PASSWORD_CHECKED));
    }

    /** The password on Fortify's login, then the second factor on its challenge, as its JSON clients send them. */
    private function signInWithFortify(string $field, int $minutesBeforeTheCode = 0): void
    {
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $user = TwoFactorUser::fixture();
        $user->forceFill([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode([self::RECOVERY_CODE], JSON_THROW_ON_ERROR)),
        ])->save();

        $this->postJson('/login', ['email' => $user->email, 'password' => 'password'])->assertOk()->assertJson(['two_factor' => true]);
        $this->assertGuest();
        $this->travel($minutesBeforeTheCode)->minutes();

        $answer = $field === 'code' ? (new Google2FA)->getCurrentOtp($secret) : self::RECOVERY_CODE;
        $this->postJson('/two-factor-challenge', [$field => $answer])->assertNoContent();
        $this->assertAuthenticatedAs($user);
    }

    private function request(): Request
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session']->driver());

        return $request;
    }
}
