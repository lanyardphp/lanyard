<?php

namespace Lanyard\Testing;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\ServiceProvider;
use Lanyard\Contracts\Assurance;
use Lanyard\Contracts\HostSessions;
use Lanyard\Sessions\IdpSessions;

/** The fake host as Lanyard's adapter, for tests. Its guests are sent to a page that doesn't exist. */
final class FakeHostServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->when(FakeHost::class)->needs(Closure::class)->give(fn (Container $app) => fn () => $app->make(IdpSessions::class));
        $this->app->singleton(FakeHost::class);
        $this->app->bindIf(HostSessions::class, FakeHost::class);
        $this->app->bindIf(Assurance::class, FakeHost::class);
    }

    /**
     * Where a host's bootstrap/app.php sends guests (redirectGuestsTo),
     * after Laravel's own default, which it sets once the HTTP kernel is made.
     */
    public function boot(): void
    {
        $redirectGuests = fn () => AuthenticationException::redirectUsing(fn () => FakeHost::LOGIN_PATH);

        $this->app->resolved(HttpKernel::class) ? $redirectGuests() : $this->app->afterResolving(HttpKernel::class, $redirectGuests);
    }
}
