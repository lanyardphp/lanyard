<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\CacheManager;
use Illuminate\Support\Facades\Artisan;
use Lanyard\Health\Readiness;
use Lanyard\Tests\PremadeSigningKeys;
use Lanyard\Tests\TestCase;
use RuntimeException;

/**
 * GET /ready as lanyard/laravel's README routes it: 200 while the database,
 * the cache and a current signing key work, 503 when one doesn't, and the
 * scheduler's heartbeat reported without deciding either. The body holds the
 * status and each check's word, nothing else.
 */
final class ReadinessTest extends TestCase
{
    public function test_it_is_ready_when_every_check_passes(): void
    {
        PremadeSigningKeys::install();
        Artisan::call('lanyard:sweep');

        $this->get('/ready')->assertOk()->assertExactJson([
            'status' => 'ready',
            'checks' => ['database' => 'ok', 'cache' => 'ok', 'signing_key' => 'ok', 'scheduler' => 'ok'],
        ]);
    }

    public function test_it_is_not_ready_without_a_database(): void
    {
        PremadeSigningKeys::install();
        Artisan::call('lanyard:sweep');
        $default = config('database.default');
        config(['database.connections.gone' => ['driver' => 'sqlite', 'database' => '/nonexistent/lanyard.sqlite', 'prefix' => '']]);
        config(['database.default' => 'gone']);

        $response = $this->get('/ready');
        config(['database.default' => $default]);

        $response->assertServiceUnavailable()->assertExactJson([
            'status' => 'not_ready',
            'checks' => ['database' => 'failing', 'cache' => 'ok', 'signing_key' => 'failing', 'scheduler' => 'ok'],
        ]);
    }

    public function test_it_is_not_ready_when_the_cache_store_throws(): void
    {
        PremadeSigningKeys::install();
        Artisan::call('lanyard:sweep');
        $caches = $this->app->make(CacheManager::class);
        $caches->extend('down', fn () => $caches->repository(new class extends ArrayStore
        {
            public function get($key): mixed
            {
                throw new RuntimeException('Connection refused');
            }

            public function put($key, $value, $seconds): bool
            {
                throw new RuntimeException('Connection refused');
            }
        }));
        config(['cache.stores.down' => ['driver' => 'down'], 'cache.default' => 'down']);

        $this->get('/ready')->assertServiceUnavailable()->assertExactJson([
            'status' => 'not_ready',
            'checks' => ['database' => 'ok', 'cache' => 'failing', 'signing_key' => 'ok', 'scheduler' => 'late'],
        ]);
    }

    public function test_it_is_not_ready_without_a_current_signing_key(): void
    {
        Artisan::call('lanyard:sweep');

        $this->get('/ready')->assertServiceUnavailable()->assertExactJson([
            'status' => 'not_ready',
            'checks' => ['database' => 'ok', 'cache' => 'ok', 'signing_key' => 'failing', 'scheduler' => 'ok'],
        ]);
    }

    public function test_it_is_not_ready_when_the_signing_key_cannot_be_decrypted(): void
    {
        PremadeSigningKeys::install();
        Artisan::call('lanyard:sweep');
        config(['lanyard.secrets' => null]);

        $this->get('/ready')->assertServiceUnavailable()->assertExactJson([
            'status' => 'not_ready',
            'checks' => ['database' => 'ok', 'cache' => 'ok', 'signing_key' => 'failing', 'scheduler' => 'ok'],
        ]);
    }

    public function test_a_heartbeat_the_cache_returns_as_a_string_counts(): void
    {
        PremadeSigningKeys::install();
        cache()->forever('lanyard:sweep:heartbeat', (string) now()->getTimestamp());

        $this->assertScheduler('ok', 'Swept just now, read back from Redis as a string');
    }

    public function test_a_late_scheduler_is_reported_and_leaves_it_ready(): void
    {
        PremadeSigningKeys::install();

        $this->assertScheduler('late', 'Never swept');

        Artisan::call('lanyard:sweep');
        $this->travel(5)->minutes();
        $this->assertScheduler('ok', 'Swept 5 minutes ago');

        $this->travel(1)->second();
        $this->assertScheduler('late', 'Swept 5 minutes and a second ago');
    }

    protected function defineRoutes($router): void
    {
        $router->get('/ready', [Readiness::class, 'response']);
    }

    private function assertScheduler(string $expected, string $when): void
    {
        $response = $this->get('/ready')->assertOk();
        $this->assertSame([
            'status' => 'ready',
            'checks' => ['database' => 'ok', 'cache' => 'ok', 'signing_key' => 'ok', 'scheduler' => $expected],
        ], $response->json(), $when);
    }
}
