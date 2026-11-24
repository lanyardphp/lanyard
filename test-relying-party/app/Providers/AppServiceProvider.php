<?php

namespace App\Providers;

use App\Support\TestClock;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        TestClock::apply();
    }
}
