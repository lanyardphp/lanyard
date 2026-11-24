<?php

namespace App\Providers;

use App\Support\TestClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        TestClock::apply();

        $this->trustProxies();
    }

    /**
     * Trusts the proxies TRUSTED_PROXIES names. A catch-all ("*", "**", or a
     * range ending in /0) trusts every hop, so the visitor's address is the
     * first X-Forwarded-For entry, which a proxy that appends to the header
     * lets the visitor write, and every limit keyed by address stops
     * counting: only in local development. REMOTE_ADDR trusts whichever peer
     * connected, which is right behind one proxy the app can't be reached
     * around. Why only local: docs/host-operations.md, "Which environments
     * relax which checks".
     */
    protected function trustProxies(): void
    {
        $proxies = array_values(array_filter(array_map(trim(...), explode(',', (string) config('app.trusted_proxies'))), fn (string $proxy) => $proxy !== ''));

        if ($proxies === []) {
            return;
        }

        $catchAll = array_filter($proxies, fn (string $proxy) => in_array($proxy, ['*', '**'], true) || self::isAZeroLengthPrefix($proxy));

        if ($catchAll !== [] && ! $this->app->isLocal()) {
            throw new RuntimeException('TRUSTED_PROXIES='.implode(',', $catchAll).' trusts every hop, so the visitor chooses the address they are counted under. Name the proxy instead (its addresses or CIDR ranges, comma-separated), or REMOTE_ADDR when exactly one proxy hop sits in front and the app cannot be reached except through it; a catch-all is only for APP_ENV=local.');
        }

        TrustProxies::at($proxies === ['*'] || $proxies === ['**'] ? $proxies[0] : $proxies);
    }

    /**
     * A range of every address: Symfony reads the prefix as a number, so
     * "/00", "/+0", "/0.0" and "/ 0" are "/0" too. Ranges that only add up to
     * every address (0.0.0.0/1,128.0.0.0/1) aren't caught.
     */
    private static function isAZeroLengthPrefix(string $proxy): bool
    {
        if (! str_contains($proxy, '/')) {
            return false;
        }

        $prefix = trim(substr($proxy, strrpos($proxy, '/') + 1));

        return is_numeric($prefix) && (float) $prefix == 0;
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
