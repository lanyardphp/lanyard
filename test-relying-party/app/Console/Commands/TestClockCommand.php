<?php

namespace App\Console\Commands;

use App\Support\TestClock;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('test-clock {seconds? : How far ahead of the real clock to run, in whole seconds; 0 for the real clock}')]
#[Description('Show or set how many seconds ahead of the real clock app A and app B run (for the SSO browser tests)')]
final class TestClockCommand extends Command
{
    public function handle(): int
    {
        if (! $this->laravel->isLocal()) {
            $this->components->error('The test clock only runs with APP_ENV=local.');

            return self::FAILURE;
        }

        $seconds = $this->argument('seconds');

        if ($seconds !== null && ! ctype_digit($seconds)) {
            $this->components->error('Give a whole number of seconds, 0 or more.');

            return self::FAILURE;
        }

        if ($seconds !== null) {
            TestClock::set((int) $seconds);
        }

        $this->line((string) TestClock::offset());

        return self::SUCCESS;
    }
}
