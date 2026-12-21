<?php

namespace Lanyard;

use Carbon\FactoryImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Router;
use Lanyard\Audit\RecordInAuditLog;
use Lanyard\Claims\AttributeClaims;
use Lanyard\Clients\Resources;
use Lanyard\Console\AccessRequestsCommand;
use Lanyard\Console\AdminCommand;
use Lanyard\Console\ApplyMinimumCommand;
use Lanyard\Console\AssignCommand;
use Lanyard\Console\BreakGlassCommand;
use Lanyard\Console\ClientCommand;
use Lanyard\Console\ClientSettingsCommand;
use Lanyard\Console\DeliveriesCommand;
use Lanyard\Console\GroupCommand;
use Lanyard\Console\MemberCommand;
use Lanyard\Console\PruneCommand;
use Lanyard\Console\PurgeCommand;
use Lanyard\Console\RevokeKeyCommand;
use Lanyard\Console\RotateKeysCommand;
use Lanyard\Console\SignalSenderCommand;
use Lanyard\Console\SweepCommand;
use Lanyard\Contracts\Assurance;
use Lanyard\Contracts\ClaimsResolver;
use Lanyard\Contracts\HostSessions;
use Lanyard\Contracts\People;
use Lanyard\Contracts\SignInGate;
use Lanyard\Exceptions\MissingAdapter;
use Lanyard\Http\Controllers\AccessRequestController;
use Lanyard\Http\Controllers\AgentRevocationController;
use Lanyard\Http\Controllers\AuthorizeController;
use Lanyard\Http\Controllers\ConsentController;
use Lanyard\Http\Controllers\DiscoveryController;
use Lanyard\Http\Controllers\EndSessionController;
use Lanyard\Http\Controllers\InteractionController;
use Lanyard\Http\Controllers\IntrospectionController;
use Lanyard\Http\Controllers\JwksController;
use Lanyard\Http\Controllers\RevocationController;
use Lanyard\Http\Controllers\SignalController;
use Lanyard\Http\Controllers\SsfConfigurationController;
use Lanyard\Http\Controllers\StreamController;
use Lanyard\Http\Controllers\TokenController;
use Lanyard\Http\Controllers\UserinfoController;
use Lanyard\Http\Interactions;
use Lanyard\Http\Middleware\AnswerSilentRequests;
use Lanyard\Http\Middleware\AuthenticateClientToken;
use Lanyard\Http\Middleware\AuthenticateUserToken;
use Lanyard\Http\Middleware\DenyFraming;
use Lanyard\Http\Middleware\IsolateBrowserPages;
use Lanyard\Http\Middleware\NoSniff;
use Lanyard\Http\Middleware\RefuseCookielessCrossSiteRequests;
use Lanyard\Http\Middleware\RequireFormBody;
use Lanyard\Http\Middleware\ThrottleMetadataDocumentFetches;
use Lanyard\Http\Middleware\ThrottleTokenRequests;
use Lanyard\Http\Middleware\ThrottleUserinfoRequests;
use Lanyard\People\UserProviderPeople;
use Lanyard\Security\HttpsRequirement;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Subjects\ForgetDeletedUsers;
use Psr\Clock\ClockInterface;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

/**
 * Lanyard in a host app: its routes, config, views, migrations, commands
 * and schedule. It never touches the host's guards, league's or Passport's
 * container bindings, or any table but its own, so a host's own Passport
 * keeps working next to it.
 *
 * The host adapter (HostSessions, Assurance, People) and the claims resolver
 * come from config when set there, else from an adapter package, else from
 * the defaults bound here: whichever provider registers first. So does the
 * clock: Carbon's, where Carbon::setTestNow() and travel() put the time,
 * unless the host binds a PSR-20 clock of its own.
 */
final class LanyardServiceProvider extends PackageServiceProvider
{
    /** @var array<class-string, string> the lanyard.* config key that may name each contract's class */
    private const array CONFIGURABLE = [
        HostSessions::class => 'adapter.sessions',
        Assurance::class => 'adapter.assurance',
        People::class => 'adapter.people',
        ClaimsResolver::class => 'claims',
    ];

    /**
     * The core's scopes beyond lanyard.scopes, added to the host's list
     * since a published scopes array replaces the package's whole: groups
     * gives the groups claim.
     */
    private const array SCOPES = [
        'groups' => 'See which of your groups this app knows',
    ];

    public function configurePackage(Package $package): void
    {
        $package->name('lanyard')
            ->hasConfigFile()
            ->hasViews()
            ->hasCommands([
                ClientCommand::class,
                ClientSettingsCommand::class,
                GroupCommand::class,
                MemberCommand::class,
                AssignCommand::class,
                AccessRequestsCommand::class,
                ApplyMinimumCommand::class,
                RotateKeysCommand::class,
                RevokeKeyCommand::class,
                SweepCommand::class,
                PruneCommand::class,
                PurgeCommand::class,
                DeliveriesCommand::class,
                SignalSenderCommand::class,
                AdminCommand::class,
                BreakGlassCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->singletonIf(ClockInterface::class, fn () => FactoryImmutable::getDefaultInstance());
        $this->app->singleton(Tables::class, fn () => new Tables((string) $this->config('table_prefix', 'lanyard_')));
        $this->app->singleton(Scopes::class, fn (Application $app) => new Scopes((array) $app->make(Repository::class)->get('lanyard.scopes')));
        $this->callAfterResolving(Scopes::class, fn (Scopes $scopes) => $scopes->add([...self::SCOPES, ...Resources::SCOPES]));
        $this->callAfterResolving(Scopes::class, fn (Scopes $scopes) => $scopes->add(Streams::SCOPES));
        $this->app->bind(HttpsRequirement::class, fn (Application $app) => new HttpsRequirement(fn (): bool => ! $app->environment('local', 'testing')));

        foreach (self::CONFIGURABLE as $contract => $configKey) {
            $configured = $this->config($configKey);

            if (is_string($configured) && $configured !== '') {
                $this->app->bind($contract, $configured);
            }
        }
    }

    public function packageBooted(): void
    {
        // Refused here, before anything is handed to it (Interactions::frontendPath()).
        $headless = Interactions::frontendPath($this->config('interactions.frontend')) !== null;

        Lanyard::useTablePrefix($this->app->make(Tables::class)->prefix);

        $this->migrations();

        $this->app->bindIf(People::class, UserProviderPeople::class);
        $this->app->bindIf(SignInGate::class, UserProviderPeople::class);
        $this->app->bindIf(ClaimsResolver::class, AttributeClaims::class);

        $this->app->bindIf(HostSessions::class, fn () => throw MissingAdapter::for(HostSessions::class, 'adapter.sessions', 'session'));
        $this->app->bindIf(Assurance::class, fn () => throw MissingAdapter::for(Assurance::class, 'adapter.assurance', 'assurance'));

        $this->refuseCookielessCrossSiteRequests();
        $this->forgetDeletedUsers();
        $this->app->make(Dispatcher::class)->subscribe(RecordInAuditLog::class);
        $this->callAfterResolving(Schedule::class, $this->schedule(...));

        // As loadRoutesFrom() does: a host's route:cache holds them already.
        if (! ($this->app instanceof CachesRoutes && $this->app->routesAreCached())) {
            $this->callAfterResolving(Router::class, fn (Router $router) => $this->routes($router, $headless));
        }
    }

    /** A lanyard.* config value, as it is now. */
    private function config(string $key, mixed $default = null): mixed
    {
        return $this->app->make(Repository::class)->get("lanyard.{$key}", $default);
    }

    /**
     * Run by the host's migrate, unless the host runs its own copies
     * (lanyard.run_migrations false). A copy keeps its migration's name, so it
     * takes that migration's place, also in a database that already ran it.
     */
    private function migrations(): void
    {
        $migrations = __DIR__.'/../database/migrations';

        $this->publishes([$migrations => $this->app->databasePath('migrations')], 'lanyard-migrations');

        if ($this->config('run_migrations', true)) {
            $this->loadMigrationsFrom($migrations);
        }
    }

    /**
     * In front of the host's session (lanyard.cross_site_refusal): the
     * provider's cookie is the host's session cookie. Through the HTTP
     * kernel, as Keyring adds its own: the kernel writes its groups over the
     * router's whenever one of them changes.
     */
    private function refuseCookielessCrossSiteRequests(): void
    {
        if (! $this->config('cross_site_refusal.enabled')) {
            return;
        }

        $this->app->make(HttpKernel::class)->prependMiddlewareToGroup(
            (string) $this->config('cross_site_refusal.group'),
            RefuseCookielessCrossSiteRequests::class,
        );
    }

    /** Subjects and grants point at no users table, so they go with the guard's Eloquent user model. */
    private function forgetDeletedUsers(): void
    {
        $config = $this->app->make(Repository::class);
        $provider = $config->get('auth.guards.'.$config->get('lanyard.guard').'.provider');
        $model = $config->get("auth.providers.{$provider}.model");

        if ($config->get("auth.providers.{$provider}.driver") === 'eloquent' && is_string($model) && is_subclass_of($model, Model::class) && is_subclass_of($model, Authenticatable::class)) {
            $this->app->make(Dispatcher::class)->listen(ForgetDeletedUsers::eventFor($model), ForgetDeletedUsers::class);
        }
    }

    private function schedule(Schedule $schedule): void
    {
        if (! $this->config('schedule')) {
            return;
        }

        // A scheduler killed mid-sweep leaves its lock behind: it runs out
        // after 10 minutes, instead of Laravel's default of a day without a
        // sweep.
        $schedule->command('lanyard:sweep')->everyMinute()->withoutOverlapping(10)->onOneServer();
        $schedule->command('lanyard:prune')->hourly()->onOneServer();

        // Only expired ones: a code is revoked as it's redeemed, and its row
        // is still read for the ID token and to catch a second redemption.
        $schedule->command('lanyard:purge --expired')->hourly()->onOneServer();

        // The next key has been in the JWKS since the last rotation, so a
        // client that refreshes its copy at least monthly has it before it
        // signs anything. A rotation from the console within the hour before
        // counts as this month's: its next key isn't promoted yet.
        $schedule->command('lanyard:keys:rotate --unless-too-soon')->monthly()->onOneServer();
    }

    /**
     * Every route answers with nosniff; the browser pages also keep their
     * URLs out of other origins' Referer (IsolateBrowserPages), and may not
     * be framed.
     */
    private function routes(Router $router, bool $headless): void
    {
        $router->middleware(NoSniff::class)->group(fn (Router $router) => $this->endpoints($router, $headless));
    }

    private function endpoints(Router $router, bool $headless): void
    {
        // Under the issuer's own path, as OpenID Connect Discovery 1.0 section 4 says.
        $issuerPath = trim((string) parse_url((string) $this->config('issuer'), PHP_URL_PATH), '/');
        $router->get(ltrim("{$issuerPath}/.well-known/openid-configuration", '/'), DiscoveryController::class)->name('lanyard.discovery');

        // The same document as OAuth metadata, the segment between host and
        // path (RFC 8414 section 3), where MCP clients look first.
        $router->get(rtrim(".well-known/oauth-authorization-server/{$issuerPath}", '/'), DiscoveryController::class)->name('lanyard.oauth-authorization-server');

        $prefix = trim((string) $this->config('routes.prefix'), '/');
        // The headers first, so what the host's middleware answers itself (a
        // 419, the cross-site refusal, a silent request's answer) has them too.
        $headers = [DenyFraming::class, IsolateBrowserPages::class];
        $web = (array) $this->config('routes.middleware');
        $browser = [...$headers, ...$web];

        // The authorization and logout endpoints take POST too (OIDC Core
        // 3.1.2.1, RP-Initiated Logout 2), sent on as the GET each stands
        // for. Without a session: a POST from the client's site carries none
        // of the browser's SameSite=Lax cookies, and the new session cookie
        // it would be answered with replaces the browser's, signing it out.
        // The GET is a top-level navigation, which carries them. A repeated
        // resource goes on as each of them (Resources::requested()).
        $router->prefix($prefix)->middleware(IsolateBrowserPages::class)->group(function (Router $router) {
            $router->post('authorize', function (Request $request, Redirector $redirector) {
                $resources = Resources::requested($request, inBody: true);

                return $redirector->route('lanyard.authorize', [...$request->post(), ...(count($resources) > 1 ? ['resource' => $resources] : [])], 303);
            });
            $router->post('logout', fn (Request $request, Redirector $redirector) => $redirector->route('lanyard.logout', $request->post(), 303));
        });

        $router->prefix($prefix)->name('lanyard.')->group(function (Router $router) use ($headers, $web, $browser, $headless) {
            // Server to server: no session. A body that isn't a form is
            // refused before the limits read it (RequireFormBody).
            $router->get('jwks', JwksController::class)->name('jwks');
            $router->post('token', TokenController::class)->middleware([RequireFormBody::class, ThrottleTokenRequests::class])->name('token');
            // RFC 7009, held to the token endpoint's limits: one budget per client, one for failures per address.
            $router->post('revoke', RevocationController::class)->middleware([RequireFormBody::class, ThrottleTokenRequests::class])->name('revoke');
            // RFC 8935 push from registered signal senders, rate limited in the controller: per address, then per sender once verified.
            $router->post('signals', SignalController::class)->name('signals');
            $router->match(['get', 'post'], 'userinfo', UserinfoController::class)
                ->middleware([ThrottleUserinfoRequests::class, AuthenticateUserToken::using('openid')])
                ->name('userinfo');
            $router->post('introspect', IntrospectionController::class)->middleware(RequireFormBody::class)->name('introspect');

            // In the browser, with the host's session. A request naming a
            // metadata document to fetch counts against its address
            // (Clients::findFor()); past that, the middleware shows a page saying so.
            $router->get('authorize', AuthorizeController::class)->middleware([...$headers, AnswerSilentRequests::class, ...$web, ThrottleMetadataDocumentFetches::class])->name('authorize');
            $router->get('logout', [EndSessionController::class, 'logOut'])->middleware([...$browser, ThrottleMetadataDocumentFetches::class])->name('logout');
            $router->post('logout/confirm', [EndSessionController::class, 'confirm'])->middleware([...$browser, ThrottleMetadataDocumentFetches::class])->name('logout.confirm');
            $router->post('access-requests', AccessRequestController::class)->middleware($browser)->name('access-requests');
            $router->post('consent', ConsentController::class)->middleware($browser)->name('consent');
            $router->post('agents/revoke', AgentRevocationController::class)->middleware($browser)->name('agents.revoke');

            // For a frontend of the host's own that shows the pages above
            // (lanyard.interactions.frontend): what one shows, and the
            // person's answer, which holds the session's lock (block()), so
            // a second answer at once reads the handle the first used.
            if ($headless) {
                $router->get('interactions/{kind}/{handle}', [InteractionController::class, 'show'])
                    ->whereIn('kind', [...Interactions::ANSWERED, Interactions::ERROR])->middleware($browser)->name('interactions.show');
                $router->post('interactions/{kind}/{handle}', [InteractionController::class, 'decide'])
                    ->whereIn('kind', Interactions::ANSWERED)->middleware($browser)->block()->name('interactions.decide');
            }
        });

        $this->ssfRoutes($router, $issuerPath, $prefix);
    }

    /**
     * The SSF transmitter's configuration, its stream management API and
     * poll delivery, server to server: no session. The configuration's well-known segment
     * goes between host and issuer path (SSF 1.0 section 7.2), unlike OIDC
     * discovery's.
     */
    private function ssfRoutes(Router $router, string $issuerPath, string $prefix): void
    {
        $router->get(rtrim(".well-known/ssf-configuration/{$issuerPath}", '/'), SsfConfigurationController::class)->name('lanyard.ssf-configuration');

        $read = AuthenticateClientToken::using('ssf.read');
        $manage = AuthenticateClientToken::using('ssf.manage');

        $router->prefix(ltrim("{$prefix}/ssf", '/'))->name('lanyard.ssf.')->controller(StreamController::class)->group(function (Router $router) use ($read, $manage) {
            $router->get('stream', 'read')->middleware($read)->name('stream.read');
            $router->post('stream', 'create')->middleware($manage)->name('stream.create');
            $router->delete('stream', 'delete')->middleware($manage)->name('stream.delete');
            $router->get('status', 'status')->middleware($read)->name('status');
            $router->post('verify', 'verify')->middleware($manage)->name('verify');
            $router->post('poll', 'poll')->middleware($read)->name('poll');
        });
    }
}
