<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Orchestra\Testbench\Attributes\ResetRefreshDatabaseState;

/**
 * A host whose database connection puts a prefix of its own in front of
 * every table and index (database.connections.*.prefix, prefix_indexes),
 * Lanyard's included. Migrated afresh before and after, since the prefix is
 * fixed once migrated.
 */
#[ResetRefreshDatabaseState]
final class ConnectionPrefixTest extends TestCase
{
    use SignsIn;

    public function test_lanyard_migrates_and_signs_people_in_under_the_connections_prefix(): void
    {
        foreach (['session_clients', 'signing_keys'] as $table) {
            $indexes = collect(Schema::getIndexes("lanyard_{$table}"))->reject(fn (array $index) => $index['primary'])->pluck('name');

            $this->assertTrue($indexes->every(fn (string $name) => str_starts_with($name, 'host_lanyard_')), "lanyard_{$table}'s indexes carry the connection's prefix: {$indexes->implode(', ')}");
        }

        Http::fake(['*' => Http::response(status: 204)]);
        $app = $this->registerApp('app');
        $this->host()->signIn(User::fixture());
        $signIn = $this->signInTo($app);
        $this->assertSame($signIn['sid'], $this->signInTo($app)['sid'], 'One live row per session and client.');

        $this->host()->endTheHostsWay();

        $this->assertSame([$signIn['sid']], $this->logoutTokenSids($app));
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $connection = 'database.connections.'.$app['config']->get('database.default');
        $app['config']->set(["{$connection}.prefix" => 'host_', "{$connection}.prefix_indexes" => true]);
    }
}
