<?php

namespace Tests\Feature;

use App\Support\TestClock;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The SSO browser tests' clock (tests/e2e/sso.ts), in a storage folder of
 * the test's own, so a clock the browser tests left in this checkout is
 * never read or removed.
 */
class TestClockTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir().'/test-clock-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->storage.'/framework');
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    public function test_locally_the_command_runs_laravels_clock_ahead_and_back(): void
    {
        $this->app['env'] = 'local';

        $this->artisan('test-clock', ['seconds' => '90'])->expectsOutput('90')->assertSuccessful();
        TestClock::apply();

        $this->assertEqualsWithDelta(time() + 90, now()->getTimestamp(), 1);
        $this->artisan('test-clock')->expectsOutput('90')->assertSuccessful();

        $this->artisan('test-clock', ['seconds' => '0'])->expectsOutput('0')->assertSuccessful();
        $this->assertFileDoesNotExist(storage_path('framework/test-clock'));
    }

    public function test_the_clock_keeps_running(): void
    {
        $this->app['env'] = 'local';
        TestClock::set(30);
        TestClock::apply();

        $before = now();
        usleep(10_000);

        $this->assertTrue(now()->greaterThan($before));
    }

    public function test_outside_local_it_is_refused_and_a_clock_left_behind_is_ignored(): void
    {
        File::put(storage_path('framework/test-clock'), '90');

        $this->artisan('test-clock', ['seconds' => '120'])->assertFailed();
        TestClock::apply();

        $this->assertSame(0, TestClock::offset());
        $this->assertEqualsWithDelta(time(), now()->getTimestamp(), 1);
        $this->assertSame('90', File::get(storage_path('framework/test-clock')));
    }

    public function test_it_takes_whole_seconds_only(): void
    {
        $this->app['env'] = 'local';

        $this->artisan('test-clock', ['seconds' => '1.5'])->assertFailed();
        $this->artisan('test-clock', ['seconds' => 'soon'])->assertFailed();

        $this->assertFileDoesNotExist(storage_path('framework/test-clock'));
    }
}
