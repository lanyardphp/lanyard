<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

/**
 * A clock running ahead of the real one, for the SSO browser tests (the
 * IdP's tests/e2e/sso.ts): instead of waiting for a new TOTP window, or for
 * a verification to grow too old for the danger zone, they move the IdP and
 * both apps forward together (app A and app B share this checkout, and so
 * the file). Every rule still applies (freshness, expiry, token times);
 * only the time they're checked against moves.
 *
 * Set only by `php artisan test-clock`, kept in a file next to the
 * maintenance-mode one, and honoured only with APP_ENV=local (app B's .env.b
 * too): not under Pest, whose tests travel from the real clock. Laravel's
 * clock moves (now(), Carbon); PHP's own (time()) doesn't.
 *
 * Three files that nothing else names, so the example app leaves them out
 * whole: this one, TestClockCommand and the ApplyTestClock listener, which
 * Laravel finds by their folders.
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

    /** Laravel's clock for this request or command, set early (ApplyTestClock). */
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
