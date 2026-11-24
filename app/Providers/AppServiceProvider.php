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
     * Trusts the proxies TRUSTED_PROXIES names. "*" trusts every hop, so the
     * visitor's address is the first X-Forwarded-For entry, which a proxy
     * that appends to the header lets the visitor write, and every limit
     * keyed by address stops counting: only in local development.
     */
    protected function trustProxies(): void
    {
        $proxies = trim((string) config('app.trusted_proxies'));

        if ($proxies === '') {
            return;
        }

        if ($proxies === '*' && ! $this->app->isLocal()) {
            throw new RuntimeException('TRUSTED_PROXIES=* trusts every hop, so the visitor chooses the address they are counted under. Name the proxy (its addresses or CIDR ranges, comma-separated) instead; * is only for APP_ENV=local.');
        }

        TrustProxies::at($proxies === '*' ? '*' : array_map(trim(...), explode(',', $proxies)));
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
