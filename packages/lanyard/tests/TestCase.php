<?php

namespace Lanyard\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Lanyard\LanyardServiceProvider;
use Lanyard\Testing\FakeHostServiceProvider;
use Lanyard\Tests\Fixtures\User;
use Orchestra\Testbench\Attributes\WithMigration;
use Orchestra\Testbench\TestCase as Testbench;

use function Orchestra\Testbench\load_migration_paths;

/**
 * Lanyard in a bare Laravel app, on the fake host. The database is whatever
 * DB_CONNECTION names (bin/ci/with-database), else SQLite in memory
 * (Testbench's default).
 */
#[WithMigration]
abstract class TestCase extends Testbench
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [LanyardServiceProvider::class, FakeHostServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('auth.providers.users.model', User::class);
    }

    /**
     * Registered for RefreshDatabase's one migration per run: the users
     * table gains the columns Fixtures\UserWithProfile maps claims from.
     */
    protected function defineDatabaseMigrations(): void
    {
        load_migration_paths($this->app, [__DIR__.'/database/migrations']);
    }
}
