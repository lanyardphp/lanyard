<?php

namespace Lanyard\Connect;

use Carbon\FactoryImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Router;
use Lanyard\Connect\Console\PruneCommand;
use Lanyard\Connect\Http\Controllers\BackchannelLogoutController;
use Lanyard\Connect\Http\Controllers\SecurityEventController;
use Lanyard\Connect\Http\Controllers\SignInController;
use Lanyard\Connect\Http\Middleware\EnsureSsoSessionIsLive;
use Psr\Clock\ClockInterface;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * The connector in an app: its routes, config, view, migrations, command and
 * schedule, the live-session check, and the page for a provider that can't
 * be used. The clock is Carbon's, where Carbon::setTestNow() and travel() put
 * the time, unless the app binds a PSR-20 clock of its own.
 */
class ConnectServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package->name('lanyard-connect')
            ->hasConfigFile()
            ->hasViews()
            ->hasCommand(PruneCommand::class);
    }

    public function packageRegistered(): void
    {
        $this->app->singletonIf(ClockInterface::class, fn () => FactoryImmutable::getDefaultInstance());
        // From the container asked, which under Octane is the request's copy.
        $this->app->bind(OidcClient::class, fn (Container $app) => $app->make(OidcClients::class)->for());
    }

    public function packageBooted(): void
    {
        $this->migrations();

        if ($this->config('live_sessions.enabled', true)) {
            $this->addLiveSessionCheck((array) $this->config('live_sessions.groups', ['web']));
        }

        $this->callAfterResolving(Schedule::class, $this->schedule(...));
        $this->callAfterResolving(ExceptionHandler::class, $this->renderProviderUnavailable(...));

        // As loadRoutesFrom() does: an app's route:cache holds them already.
        if (! ($this->app instanceof CachesRoutes && $this->app->routesAreCached())) {
            $this->callAfterResolving(Router::class, $this->routes(...));
        }
    }

    /** A lanyard-connect.* config value, as it is now. */
    private function config(string $key, mixed $default = null): mixed
    {
        return $this->app->make(Repository::class)->get("lanyard-connect.{$key}", $default);
    }

    /**
     * Run by the app's migrate, unless the app runs its own copies
     * (lanyard-connect.run_migrations false). A copy keeps its migration's
     * name, so it takes that migration's place, also in a database that
     * already ran it.
     */
    private function migrations(): void
    {
        $migrations = __DIR__.'/../database/migrations';

        $this->publishes([$migrations => $this->app->databasePath('migrations')], 'lanyard-connect-migrations');

        if ($this->config('run_migrations', true)) {
            $this->loadMigrationsFrom($migrations);
        }
    }

    private function schedule(Schedule $schedule): void
    {
        if (! $this->config('schedule', true) || ! $this->app->make(SsoSessions::class)->canPrune()) {
            return;
        }

        $schedule->command('lanyard-connect:prune')->daily()->onOneServer();
    }

    /**
     * In the groups, ahead of authentication, so a session whose provider session ended is a guest there.
     *
     * @param  array<int, string>  $groups
     */
    private function addLiveSessionCheck(array $groups): void
    {
        // Through the kernel, not the router: the kernel copies its groups over the router's.
        $this->callAfterResolving(HttpKernel::class, function (HttpKernel $kernel) use ($groups) {
            $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, EnsureSsoSessionIsLive::class);

            foreach ($groups as $group) {
                $kernel->appendMiddlewareToGroup($group, EnsureSsoSessionIsLive::class);
            }
        });
    }

    /**
     * A browser gets a page that says the provider can't be used (502: the
     * upstream failed); a JSON caller gets the app's error. A renderable is
     * given no container, so it uses the one that made the handler.
     */
    private function renderProviderUnavailable(ExceptionHandler $handler, Container $app): void
    {
        if (! method_exists($handler, 'renderable')) {
            return;
        }

        $handler->renderable(fn (ProviderUnavailable $exception, Request $request): ?Response => $request->expectsJson()
            ? null
            : $app->make(ResponseFactory::class)->view('lanyard-connect::unavailable', ['reason' => $exception->getMessage()], 502));
    }

    private function routes(Router $router): void
    {
        $providers = $this->app->make(Providers::class)->names();

        // A published config file may predate a key, so each falls back to its default.
        $path = fn (string $route, string $default): string|false => $this->config("routes.{$route}") ?? $default;
        $initiateLogin = $path('initiate_login', 'auth/initiate-login');

        $router->middleware($this->config('routes.middleware') ?? ['web'])->group(function (Router $router) use ($path, $providers, $initiateLogin) {
            if ($signIn = $path('sign_in', 'login')) {
                $router->get($signIn.'/{provider?}', [SignInController::class, 'redirect'])
                    ->middleware('guest')->whereIn('provider', $providers)->name('login');
            }

            if ($initiateLogin) {
                $router->get($initiateLogin, [SignInController::class, 'initiate'])->name('oidc.initiate-login');
            }

            if ($callback = $path('callback', 'auth/callback')) {
                $router->get($callback, [SignInController::class, 'callback'])->name('oidc.callback');
            }

            if ($signOut = $path('sign_out', 'logout')) {
                $router->post($signOut, [SignInController::class, 'logout'])->middleware('auth')->name('logout');
            }
        });

        // A login a provider starts may come as a POST (OIDC Core section 4),
        // sent on as the GET it stands for. Outside every middleware group:
        // a POST from the provider's site carries none of the browser's
        // SameSite=Lax cookies, and the new session cookie it would be
        // answered with replaces the browser's, signing it out here. The GET
        // is a top-level navigation, which carries them.
        if ($initiateLogin) {
            $router->post($initiateLogin, fn (Request $request, Redirector $redirector) => $redirector->route('oidc.initiate-login', $request->post(), 303));
        }

        // Server to server from the provider: outside every middleware group,
        // so no session and no CSRF token (the signed logout token is the
        // proof). No rate limit either: logout tokens all come from the
        // provider's few addresses, often many at once, and one refused with
        // a 429 may never be sent again.
        if ($backchannelLogout = $path('backchannel_logout', 'api/oidc/backchannel-logout')) {
            $router->post($backchannelLogout.'/{provider?}', BackchannelLogoutController::class)
                ->whereIn('provider', $providers)
                ->name('oidc.backchannel-logout');
        }

        // Shared Signals push (RFC 8935), server to server like back-channel
        // logout and outside every group for the same reasons. The SET's iss
        // names the provider, so one URL serves them all.
        if ($ssfEvents = $path('ssf_events', 'api/ssf/events')) {
            $router->post($ssfEvents, SecurityEventController::class)->name('oidc.ssf-events');
        }
    }
}
