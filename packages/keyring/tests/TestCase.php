<?php

namespace Lanyard\Keyring\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Keyring\Facades\Keyring;
use Keyring\Factors\Password;
use Keyring\Factors\WebAuthn;
use Keyring\KeyringServiceProvider as KeyringItself;
use Keyring\Testing\InteractsWithKeyring;
use Lanyard\Keyring\KeyringServiceProvider;
use Lanyard\Keyring\Tests\Fixtures\User;
use Lanyard\LanyardServiceProvider;
use Orchestra\Testbench\Attributes\WithMigration;
use Orchestra\Testbench\TestCase as Testbench;

use function Orchestra\Testbench\load_migration_paths;

/**
 * Lanyard in a bare Laravel app with Keyring, through this adapter. The
 * database is whatever DB_CONNECTION names (bin/ci/with-database), else
 * SQLite in memory (Testbench's default).
 */
#[WithMigration]
abstract class TestCase extends Testbench
{
    use InteractsWithKeyring, RefreshDatabase;

    /** A password and security keys whose maker vouches for them (AAL3), the factors the fixture's people have. */
    protected function setUp(): void
    {
        parent::setUp();

        Keyring::factors([Password::class, WebAuthn::securityKeys()->requireAttestation()]);
    }

    protected function getPackageProviders($app): array
    {
        return [KeyringItself::class, LanyardServiceProvider::class, KeyringServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'auth.providers.users.model' => User::class,
            'keyring.enrollment_url' => '/settings/security',
            'keyring.password_change_url' => '/settings/security',
        ]);
    }

    /**
     * Registered for RefreshDatabase's one migration per run. loadMigrationsFrom()
     * would, once the database is migrated, migrate and roll back again around
     * every test, which on PostgreSQL and MySQL costs more than the test.
     */
    protected function defineDatabaseMigrations(): void
    {
        load_migration_paths($this->app, [__DIR__.'/../vendor/keyring/keyring/database/migrations', __DIR__.'/database/migrations']);
    }
}
