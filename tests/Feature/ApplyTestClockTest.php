<?php

namespace Tests\Feature;

use Illuminate\Console\Application as Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The browser tests' clock is set before each request is routed and when
 * artisan starts, in an app whose environment is local from the start; an
 * app a test switches to local keeps the real clock, so a clock file left in
 * a checkout never moves PHPUnit's. In a storage folder of the test's own,
 * as TestClockTest's.
 */
class ApplyTestClockTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir().'/apply-test-clock-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->storage.'/framework');
        $this->app->useStoragePath($this->storage);
        File::put(storage_path('framework/test-clock'), '90');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    public function test_locally_a_request_runs_laravels_clock_ahead(): void
    {
        $this->startLocal();

        $this->get('/up');

        $this->assertEqualsWithDelta(time() + 90, now()->getTimestamp(), 1);
    }

    public function test_locally_artisan_starting_runs_it_ahead(): void
    {
        $this->startLocal();

        $this->startArtisan();

        $this->assertEqualsWithDelta(time() + 90, now()->getTimestamp(), 1);
    }

    public function test_an_app_a_test_switches_to_local_keeps_the_real_clock(): void
    {
        $this->app['env'] = 'local';

        $this->get('/up');
        $this->startArtisan();

        $this->assertEqualsWithDelta(time(), now()->getTimestamp(), 1);
    }

    /** As the console kernel does for each `php artisan` run. */
    private function startArtisan(): void
    {
        new Artisan($this->app, $this->app['events'], $this->app->version());
    }

    /** As APP_ENV=local in .env does. */
    private function startLocal(): void
    {
        config(['app.env' => 'local']);
        $this->app['env'] = 'local';
    }
}
