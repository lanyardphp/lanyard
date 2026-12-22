<?php

namespace Lanyard\Connect;

use Carbon\FactoryImmutable;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Validated;
use Illuminate\Auth\Passwords\PasswordBrokerManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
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
 * schedule, the live-session check, the page for a provider that can't be
 * used, and the password path closed for SSO domains. The clock is Carbon's,
 * where Carbon::setTestNow() and travel() put the time, unless the app binds
 * a PSR-20 clock of its own.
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
        $this->app->bind(HttpsRequirement::class, fn (Application $app) => new HttpsRequirement(fn (): bool => ! $app->environment('local', 'testing')));
    }

    public function packageBooted(): void
    {
        $this->migrations();

        if ($this->config('live_sessions.enabled', true)) {
            $this->addLiveSessionCheck((array) $this->config('live_sessions.groups', ['web']));
        }

        $this->callAfterResolving(Schedule::class, $this->schedule(...));
        $this->callAfterResolving(Dispatcher::class, $this->closePasswordPathForSsoDomains(...));
        $this->callAfterResolving(Dispatcher::class, $this->disconnectIdentitiesAtPasswordReset(...));
        $this->callAfterResolving(AuthManager::class, $this->closePasswordPathInUserProviders(...));
        $this->app->extend('auth.password', $this->closePasswordPathInResets(...));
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
     * Every password check a guard makes refuses a user whose email is at an
     * SSO domain, before they're signed in. The user providers below refuse
     * first; this covers a guard on a provider driver of the app's own.
     */
    private function closePasswordPathForSsoDomains(Dispatcher $events): void
    {
        $events->listen(Validated::class, fn (Validated $event) => $this->app->make(SsoDomains::class)->assertMayUsePassword($event->user));
    }

    /**
     * A password reset proves who holds the mailbox, so the identities linked
     * to the account before it can't be trusted: whoever registered the
     * address before its owner came may have connected their own. Each is
     * disconnected and the sessions it signed in end; the owner connects
     * theirs again. Breeze's and Fortify's resets fire the event, for any
     * broker: a reset of another user table's is someone else's and
     * disconnects nothing (ShadowUsers::unlinkAll()).
     */
    private function disconnectIdentitiesAtPasswordReset(Dispatcher $events): void
    {
        $events->listen(PasswordReset::class, function (PasswordReset $event) {
            if (! $event->user instanceof Model) {
                return;
            }

            $sessions = $this->app->make(SsoSessions::class);

            foreach ($this->app->make(ShadowUsers::class)->unlinkAll($event->user) as $provider => $sub) {
                $sessions->endSignedInBy($provider, $sub);
            }
        });
    }

    /**
     * Laravel's eloquent and database user providers, each subclassed so
     * every password check through it refuses a user at an SSO domain, also
     * one that skips the guard (Fortify's two-factor login), while it stays
     * an EloquentUserProvider or DatabaseUserProvider to code that asks.
     * Each is made from the container the guard asks, which under Octane is
     * the request's copy.
     */
    private function closePasswordPathInUserProviders(AuthManager $auth): void
    {
        $auth->provider('eloquent', static fn (Container $app, array $config) => new SsoDomainsEloquentUserProvider(
            $app->make(Hasher::class),
            $config['model'],
            $app->make(SsoDomains::class),
        ));
        $auth->provider('database', static fn (Container $app, array $config) => new SsoDomainsDatabaseUserProvider(
            $app->make(ConnectionResolverInterface::class)->connection($config['connection'] ?? null),
            $app->make(Hasher::class),
            $config['table'],
            $app->make(SsoDomains::class),
        ));
    }

    /**
     * Laravel's password brokers, each wrapped so a reset link or a reset
     * for an email at an SSO domain is refused (SsoDomainsPasswordBroker):
     * Breeze's and Fortify's reset routes need no change. Each is made from
     * the container that made the brokers, under Octane the request's copy.
     */
    private function closePasswordPathInResets(PasswordBrokerManager $brokers, Application $app): PasswordBrokerManager
    {
        return new SsoDomainsPasswordBrokerManager($app, static fn () => $app->make(SsoDomains::class));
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
        // As literal text: whereIn() joins them into a pattern as they are.
        $providers = array_map(preg_quote(...), $this->app->make(Providers::class)->names());

        // A published config file may predate a key, so each falls back to its default.
        $path = fn (string $route, string $default): string|false => $this->config("routes.{$route}") ?? $default;
        $name = fn (string $route, string $default): string => $this->config("routes.names.{$route}") ?? $default;
        $initiateLogin = $path('initiate_login', 'auth/initiate-login');

        $router->middleware($this->config('routes.middleware') ?? ['web'])->group(function (Router $router) use ($path, $name, $providers, $initiateLogin) {
            if ($signIn = $path('sign_in', 'login')) {
                $router->get($signIn.'/{provider?}', [SignInController::class, 'redirect'])
                    ->middleware('guest')->whereIn('provider', $providers)->name($name('sign_in', 'login'));
            }

            if ($email = $path('email', 'auth/email')) {
                $router->post($email, [SignInController::class, 'email'])->middleware('guest')->name('oidc.email');
            }

            if ($link = $path('link', 'auth/link')) {
                $confirmed = ['auth', ...(array) ($this->config('routes.link_middleware') ?? ['password.confirm'])];

                $router->post($link.'/{provider?}', [SignInController::class, 'link'])
                    ->middleware($confirmed)->whereIn('provider', $providers)->name('oidc.link');
                $router->delete($link.'/{provider?}', [SignInController::class, 'unlink'])
                    ->middleware($confirmed)->whereIn('provider', $providers)->name('oidc.unlink');
            }

            if ($initiateLogin) {
                $router->get($initiateLogin, [SignInController::class, 'initiate'])->name('oidc.initiate-login');
            }

            // One redirect URI per provider, so an answer is only ever taken
            // as its own provider's (the controller checks it against the
            // flow's): the path alone with one provider, the path and the
            // provider's name with more (OidcClients::callbackUrl()).
            if ($callback = $path('callback', 'auth/callback')) {
                $router->get($callback.'/{provider?}', [SignInController::class, 'callback'])
                    ->whereIn('provider', $providers)->name('oidc.callback');
            }

            if ($signOut = $path('sign_out', 'logout')) {
                $router->post($signOut, [SignInController::class, 'logout'])->middleware('auth')->name($name('sign_out', 'logout'));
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
