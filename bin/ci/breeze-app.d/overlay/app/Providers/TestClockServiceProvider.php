<?php

namespace App\Providers;

use App\Support\TestClock;
use Illuminate\Support\ServiceProvider;

final class TestClockServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        TestClock::apply();
    }
}
