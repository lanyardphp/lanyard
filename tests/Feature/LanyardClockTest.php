<?php

namespace Tests\Feature;

use App\Support\TestClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Psr\Clock\ClockInterface;
use Tests\TestCase;

/**
 * Lanyard reads this app's clock: the browser tests' test clock moves it
 * with Laravel's, under the immutable dates AppServiceProvider asks for. In
 * a storage folder of the test's own, as TestClockTest's.
 */
class LanyardClockTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir().'/lanyard-clock-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->storage.'/framework');
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    public function test_the_test_clock_moves_lanyards_clock_with_laravels(): void
    {
        $this->app['env'] = 'local';
        $this->assertInstanceOf(CarbonImmutable::class, Date::now());

        TestClock::set(120);
        TestClock::apply();

        $this->assertEqualsWithDelta(time() + 120, app(ClockInterface::class)->now()->getTimestamp(), 1);
        $this->assertEqualsWithDelta(Date::now()->getTimestamp(), app(ClockInterface::class)->now()->getTimestamp(), 1);
    }
}
