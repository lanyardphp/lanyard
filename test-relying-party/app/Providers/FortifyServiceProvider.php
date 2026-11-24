<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;

/**
 * The app's own login, registration and password reset, with two-factor
 * authentication, beside "Sign in with SSO": Fortify, headless, with this
 * app's Blade views (resources/views/auth). Off unless AUTH_LOCAL_LOGIN is
 * true (auth.local_login); config/lanyard-connect.php then moves the
 * connector's login and logout to sso/login and sso/logout.
 */
class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Fortify::$registersRoutes = $this->enabled();
    }

    public function boot(): void
    {
        if (! $this->enabled()) {
            return;
        }

        // The users table's local-login columns and password_reset_tokens.
        $this->loadMigrationsFrom(database_path('migrations/local-login'));

        Fortify::viewPrefix('auth.');
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by(Str::transliterate(Str::lower($request->string(Fortify::username())->value()).'|'.$request->ip())));
        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(5)
            ->by((string) $request->session()->get('login.id')));
    }

    private function enabled(): bool
    {
        return (bool) $this->app->make('config')->get('auth.local_login');
    }
}
