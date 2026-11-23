<?php

namespace Lanyard\Tests\Feature;

use Lanyard\LanyardServiceProvider;
use Lanyard\Testing\FakeHostServiceProvider;
use Lanyard\Tests\Fixtures\HostClockServiceProvider;
use Lanyard\Tests\TestCase;
use Psr\Clock\ClockInterface;

/** A host that binds a PSR-20 clock of its own, in a provider registered before Lanyard's: Lanyard reads that one. */
final class HostClockTest extends TestCase
{
    public function test_a_hosts_own_clock_wins(): void
    {
        $this->assertSame('2040-06-07 08:09:10', app(ClockInterface::class)->now()->format('Y-m-d H:i:s'));
    }

    protected function getPackageProviders($app): array
    {
        return [HostClockServiceProvider::class, LanyardServiceProvider::class, FakeHostServiceProvider::class];
    }
}
