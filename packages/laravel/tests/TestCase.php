<?php

namespace Lanyard\Laravel\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Lanyard\LanyardServiceProvider;
use Lanyard\Laravel\LaravelServiceProvider;
use Lanyard\Laravel\Tests\Fixtures\BreezeAuth;
use Lanyard\Laravel\Tests\Fixtures\OwnFactors;
use Lanyard\Laravel\Tests\Fixtures\PasskeysAuth;
use Lanyard\Laravel\Tests\Fixtures\User;
use Orchestra\Testbench\Attributes\WithMigration;
use Orchestra\Testbench\TestCase as Testbench;

use function Orchestra\Testbench\load_migration_paths;

/**
 * Lanyard in a bare Laravel app on its own auth, through this adapter, with
 * a host's sign in, sign out and password confirmation as Breeze has them,
 * a second factor and security keys of the host's own (OwnFactors), and
 * laravel/passkeys' sign in and confirmation.
 * The database is whatever DB_CONNECTION names (bin/ci/with-database), else
 * SQLite in memory (Testbench's default).
 */
#[WithMigration]
abstract class TestCase extends Testbench
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [LanyardServiceProvider::class, LaravelServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('auth.providers.users.model', User::class);
    }

    /** @param  Router  $router */
    protected function defineWebRoutes($router): void
    {
        $router->get('/', fn () => 'home');
        $router->get('/dashboard', fn () => 'dashboard')->middleware('auth');
        $router->get('/login', fn () => 'the sign-in form')->middleware('guest')->name('login');
        $router->post('/login', [BreezeAuth::class, 'login'])->middleware('guest');
        $router->post('/logout', [BreezeAuth::class, 'logout'])->middleware('auth')->name('logout');
        $router->post('/logout-current-device', [BreezeAuth::class, 'logoutCurrentDevice'])->middleware('auth');
        $router->post('/logout-other-devices', [BreezeAuth::class, 'logoutOtherDevices'])->middleware('auth');
        $router->get('/confirm-password', fn () => 'the confirm form')->middleware('auth')->name('password.confirm');
        $router->post('/confirm-password', [BreezeAuth::class, 'confirmPassword'])->middleware('auth');
        $router->post('/reset-password', [BreezeAuth::class, 'resetPassword'])->middleware('guest');
        $router->post('/login-with-code', [OwnFactors::class, 'loginWithCode'])->middleware('guest');
        $router->post('/login-with-key', [OwnFactors::class, 'loginWithKey'])->middleware('guest');
        $router->get('/confirm-with-code', fn () => 'the code form')->middleware('auth')->name('code.confirm');
        $router->post('/confirm-with-code', [OwnFactors::class, 'confirmWithCode'])->middleware('auth');
        $router->post('/confirm-with-key', [OwnFactors::class, 'confirmWithKey'])->middleware('auth');
        $router->post('/passkeys/login', [PasskeysAuth::class, 'login'])->middleware('guest');
        $router->post('/passkeys/confirm', [PasskeysAuth::class, 'confirm'])->middleware('auth');
    }

    /**
     * Registered for RefreshDatabase's one migration per run: the users
     * table soft deletes, for a host whose model does.
     */
    protected function defineDatabaseMigrations(): void
    {
        load_migration_paths($this->app, [__DIR__.'/database/migrations']);
    }
}
