<?php

namespace Lanyard\Directory\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Lanyard\Directory\DirectoryServiceProvider;
use Lanyard\Directory\Tests\Fixtures\User;
use Lanyard\LanyardServiceProvider;
use Lanyard\Testing\FakeHostServiceProvider;
use Orchestra\Testbench\Attributes\WithMigration;
use Orchestra\Testbench\TestCase as Testbench;

/**
 * The directory in a bare Laravel app, on Lanyard's fake host, with a
 * registration page of the host's own at /register. The database is
 * whatever DB_CONNECTION names (bin/ci/with-database), else SQLite in
 * memory (Testbench's default).
 */
#[WithMigration]
abstract class TestCase extends Testbench
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        PremadeSigningKeys::install();
    }

    protected function getPackageProviders($app): array
    {
        return [LanyardServiceProvider::class, FakeHostServiceProvider::class, DirectoryServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function defineRoutes($router): void
    {
        Route::get('register', fn () => 'The host\'s registration page')->middleware('web')->name('register');
    }
}
