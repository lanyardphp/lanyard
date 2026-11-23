<?php

namespace Lanyard\Connect\Tests\Fixtures;

use DateTimeImmutable;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;

/** An app's clock: stopped at one moment. */
final class HostClockServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance(ClockInterface::class, new class implements ClockInterface
        {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2040-06-07 08:09:10');
            }
        });
    }
}
