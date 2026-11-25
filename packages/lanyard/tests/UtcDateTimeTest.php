<?php

namespace Lanyard\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Lanyard\Support\UtcDateTime;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class UtcDateTimeTest extends TestCase
{
    public function test_now_is_the_clocks_now_in_utc(): void
    {
        $clock = new class implements ClockInterface
        {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-10-25 02:30:00', new DateTimeZone('Europe/Amsterdam'));
            }
        };

        $now = UtcDateTime::now($clock);

        $this->assertSame('UTC', $now->getTimezone()->getName());
        $this->assertSame($clock->now()->getTimestamp(), $now->getTimestamp());
    }

    public function test_parse_reads_a_stored_time_as_utc(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Europe/Amsterdam');

        try {
            $parsed = UtcDateTime::parse('2026-10-25 01:30:00');
        } finally {
            date_default_timezone_set($previous);
        }

        $this->assertSame('UTC', $parsed->getTimezone()->getName());
        $this->assertSame(1792891800, $parsed->getTimestamp());
    }
}
