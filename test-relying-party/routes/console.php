<?php

use App\Support\TestClock;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('test-clock {seconds? : How far ahead of the real clock to run, in whole seconds; 0 for the real clock}', function (?string $seconds = null) {
    if (! app()->isLocal()) {
        $this->components->error('The test clock only runs with APP_ENV=local.');

        return 1;
    }

    if ($seconds !== null && ! ctype_digit($seconds)) {
        $this->components->error('Give a whole number of seconds, 0 or more.');

        return 1;
    }

    if ($seconds !== null) {
        TestClock::set((int) $seconds);
    }

    $this->line((string) TestClock::offset());
})->purpose('Show or set how many seconds ahead of the real clock app A and app B run (for the SSO browser tests)');
