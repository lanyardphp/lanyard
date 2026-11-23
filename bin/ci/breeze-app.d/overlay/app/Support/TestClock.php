<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

/**
 * A clock running ahead of the real one, a copy of the starter's
 * (app/Support/TestClock.php in the IdP repo), so the conformance bridge can
 * move this app's time forward the way it moves the starter's instead of
 * waiting for it. Every rule still applies; only the time they're checked
 * against moves.
 *
 * Set only by `php artisan test-clock`, kept in a file next to the
 * maintenance-mode one, and honoured only with APP_ENV=local: not under
 * PHPUnit, whose tests travel from the real clock. Laravel's clock moves
 * (now(), Carbon); PHP's own (time()) doesn't.
 */
final class TestClock
{
    /** How many seconds ahead of the real clock the app runs. */
    public static function offset(): int
    {
        if (! app()->isLocal() || ! File::exists(self::file())) {
            return 0;
        }

        return (int) File::get(self::file());
    }

    /** Run the given number of seconds ahead of the real clock from the next request on; 0 for the real clock. */
    public static function set(int $seconds): void
    {
        if ($seconds === 0) {
            File::delete(self::file());

            return;
        }

        // Written whole (a new file renamed into place), so no request reads it half done.
        File::replace(self::file(), (string) $seconds);
    }

    /** Laravel's clock for this request or command, set early (TestClockServiceProvider). */
    public static function apply(): void
    {
        $offset = self::offset();

        if ($offset === 0) {
            return;
        }

        Carbon::setTestNow(fn (CarbonInterface $now) => $now->addSeconds($offset));
    }

    private static function file(): string
    {
        return storage_path('framework/test-clock');
    }
}
