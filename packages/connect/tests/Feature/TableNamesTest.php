<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\TestCase;
use Orchestra\Testbench\Attributes\ResetRefreshDatabaseState;
use PHPUnit\Framework\Attributes\Test;

/**
 * An app that already has a table named as one of the connector's names the
 * connector's others (lanyard-connect.tables).
 *
 * Its schema is its own, so it migrates fresh, and so does the class after it.
 * Otherwise, on PostgreSQL and MySQL, whether it got a fresh schema or one an
 * earlier test left (with the connector's default names) depended on where it
 * fell in the run.
 */
#[ResetRefreshDatabaseState]
class TableNamesTest extends TestCase
{
    #[Test]
    public function the_connector_keeps_its_rows_in_the_tables_named_and_leaves_the_apps_own_alone(): void
    {
        DB::table('sso_sessions')->insert(['token' => 'the app’s own']);
        $idp = new FakeIdp;

        $this->signIn($idp)->assertRedirect(url('/'));

        $this->assertSame(1, DB::table('connect_sessions')->count());
        $this->assertSame(1, DB::table('connect_identities')->count());

        $this->postLogoutToken($idp->logoutToken())->assertOk();

        $this->assertSame(0, DB::table('connect_sessions')->count());
        $this->assertSame(['the app’s own'], DB::table('sso_sessions')->pluck('token')->all());
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('lanyard-connect.tables', ['sessions' => 'connect_sessions', 'identities' => 'connect_identities']);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(__DIR__.'/../Fixtures/apps-own-tables');
    }
}
