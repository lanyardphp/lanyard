<?php

namespace Lanyard\Connect\Tests\Feature;

use Lanyard\Connect\ConnectServiceProvider;
use Lanyard\Connect\Tests\Fixtures\HostClockServiceProvider;
use Lanyard\Connect\Tests\TestCase;
use Psr\Clock\ClockInterface;

/** An app that binds a PSR-20 clock of its own, in a provider registered before the connector's: the connector reads that one. */
final class HostClockTest extends TestCase
{
    public function test_an_apps_own_clock_wins(): void
    {
        $this->assertSame('2040-06-07 08:09:10', app(ClockInterface::class)->now()->format('Y-m-d H:i:s'));
    }

    protected function getPackageProviders($app): array
    {
        return [HostClockServiceProvider::class, ConnectServiceProvider::class];
    }
}
