<?php

namespace Lanyard\Directory;

use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Routing\Router;
use Lanyard\Directory\Contracts\Invitations as InvitationsContract;
use Lanyard\Directory\Http\InvitationController;
use Lanyard\Directory\Http\InvitesController;
use Lanyard\Directory\Http\Problem;
use Lanyard\Directory\Http\UsersController;
use Lanyard\Directory\Listeners\ForgetSomeoneElsesInvitation;
use Lanyard\Http\BearerToken;
use Lanyard\Http\Middleware\AuthenticateClientToken;
use Lanyard\Http\Middleware\DenyFraming;
use Lanyard\Http\Middleware\IsolateBrowserPages;
use Lanyard\Http\Middleware\NoSniff;
use Lanyard\Scopes;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

/**
 * The directory, installed: its routes and config, its two scopes on
 * Lanyard's list (each given to a client only when registered with it), its
 * rate limits, and the invitations a host's registration asks about, which
 * only the invitee's sign in keeps.
 */
final class DirectoryServiceProvider extends PackageServiceProvider
{
    /** @var array<string, string> name => what it lets a client do */
    private const array SCOPES = [
        'directory.read' => 'Look up the names of people who use the app',
        'directory.invite' => 'Invite people to the app by email',
    ];

    public function configurePackage(Package $package): void
    {
        $package->name('lanyard-directory')
            ->hasConfigFile();
    }

    public function packageRegistered(): void
    {
        $this->app->bindIf(InvitationsContract::class, Invitations::class);
        $this->callAfterResolving(Scopes::class, fn (Scopes $scopes) => $scopes->add(self::SCOPES));
    }

    public function packageBooted(): void
    {
        $this->callAfterResolving(RateLimiter::class, $this->rateLimits(...));

        // Made when each sign in comes, from the container the events dispatcher was made with.
        $this->app->make(Dispatcher::class)->listen(Login::class, ForgetSomeoneElsesInvitation::class);

        // As loadRoutesFrom() does: a host's route:cache holds them already.
        if (! ($this->app instanceof CachesRoutes && $this->app->routesAreCached())) {
            $this->callAfterResolving(Router::class, $this->routes(...));
        }
    }

    /**
     * A limit's callback is given no container, so it uses the one that
     * made the limiter: under Octane, the request's copy, unless the host
     * made the limiter at boot.
     */
    private function rateLimits(RateLimiter $limiter, Container $app): void
    {
        $limiter->for('lanyard-directory', fn (Request $request) => self::perClient($app, $request, 'lanyard-directory', 'per_minute'));
        $limiter->for('lanyard-directory-invites', fn (Request $request) => self::perClient($app, $request, 'lanyard-directory-invites', 'invites_per_minute'));
    }

    /** Per calling client, read when it's asked, so a changed limit holds at once. */
    private static function perClient(Container $app, Request $request, string $name, string $configKey): Limit
    {
        return Limit::perMinute((int) $app->make(Repository::class)->get("lanyard-directory.{$configKey}"))
            ->by($name.'|'.($app->make(BearerToken::class)->of($request)->client_id ?? $request->ip()))
            ->response(fn (Request $request, array $headers) => Problem::tooManyRequests($headers));
    }

    private function routes(Router $router): void
    {
        $config = $this->app->make(Repository::class);
        $prefix = trim((string) $config->get('lanyard.routes.prefix'), '/');
        $api = (string) ($config->get('lanyard-directory.routes.api') ?? "{$prefix}/directory");
        $invitation = (string) ($config->get('lanyard-directory.routes.invitation') ?? "{$prefix}/invitations/continue");

        // Server to server: a client's own access token with the scope, no session.
        $router->prefix($api)->name('lanyard.directory.')->middleware(NoSniff::class)->group(function (Router $router) {
            $router->get('users', UsersController::class)
                ->middleware([AuthenticateClientToken::using('directory.read'), ThrottleRequests::using('lanyard-directory')])
                ->name('users');

            $router->post('invites', InvitesController::class)
                ->middleware([AuthenticateClientToken::using('directory.invite'), ThrottleRequests::using('lanyard-directory-invites')])
                ->name('invites');
        });

        // In the browser, with the host's session. Signed by this provider, so the
        // link only goes where an invitation said, for whom it said; the
        // signed URL stays out of other origins' Referer, the page out of
        // frames, and nothing it answers is sniffed.
        $router->get($invitation, InvitationController::class)
            ->middleware([NoSniff::class, DenyFraming::class, IsolateBrowserPages::class, ...(array) $config->get('lanyard.routes.middleware'), ValidateSignature::class])
            ->name('lanyard.directory.invitation');
    }
}
