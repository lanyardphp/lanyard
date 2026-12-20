<?php

namespace App\Listeners;

use App\Support\TestClock;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Routing\Events\Routing;

/**
 * Sets the test clock before each request is routed and when artisan starts
 * (once a command, in its own process). Laravel finds this listener by its
 * folder, as it finds TestClockCommand, so nothing else names the test clock
 * and a template can leave its files out whole (TestClock).
 */
final class ApplyTestClock
{
    public function handle(Routing|ArtisanStarting $event): void
    {
        // The environment the app started in, not one a test switches it
        // to: a clock file left in a checkout never moves PHPUnit's clock.
        if (config('app.env') !== 'local') {
            return;
        }

        TestClock::apply();
    }
}
