<?php

namespace Lanyard\Connect\Tests\Feature;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Lanyard\Connect\Tests\TestCase;
use Psr\Clock\ClockInterface;

/**
 * The connector's clock (PSR-20) is Laravel's: wherever a test or an app puts
 * Laravel's time (Carbon::setTestNow(), travel(), a test-now closure such as
 * the relying party's test clock), the connector reads it, whichever date
 * class the app uses. An app's own clock binding wins (HostClockTest).
 */
final class ClockTest extends TestCase
{
    protected function tearDown(): void
    {
        Date::useDefault();

        parent::tearDown();
    }

    public function test_it_reads_carbons_test_now(): void
    {
        Carbon::setTestNow('2031-02-03 04:05:06');

        $this->assertSame('2031-02-03 04:05:06', $this->clock()->now()->format('Y-m-d H:i:s'));
    }

    public function test_it_reads_a_test_now_that_runs_ahead_of_the_real_clock(): void
    {
        Carbon::setTestNow(fn (CarbonInterface $now) => $now->addSeconds(90));

        $this->assertEqualsWithDelta((new DateTimeImmutable)->getTimestamp() + 90, $this->clock()->now()->getTimestamp(), 1);
    }

    public function test_it_travels_with_the_test(): void
    {
        $this->travel(5)->minutes();
        $this->assertEqualsWithDelta((new DateTimeImmutable)->getTimestamp() + 300, $this->clock()->now()->getTimestamp(), 1);

        $this->travelTo(CarbonImmutable::parse('2030-01-01 12:00:00'));
        $this->assertSame('2030-01-01 12:00:00', $this->clock()->now()->format('Y-m-d H:i:s'));
    }

    public function test_it_reads_the_same_second_as_laravel_whichever_date_class_the_host_uses(): void
    {
        $this->freezeSecond();
        $this->assertSame(Date::now()->getTimestamp(), $this->clock()->now()->getTimestamp());

        Date::use(CarbonImmutable::class);
        $this->travel(1)->hour();

        $this->assertInstanceOf(CarbonImmutable::class, Date::now());
        $this->assertSame(Date::now()->getTimestamp(), $this->clock()->now()->getTimestamp());
    }

    private function clock(): ClockInterface
    {
        return app(ClockInterface::class);
    }
}
