<?php

namespace Lanyard\Laravel;

use Closure;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\Model;
use Lanyard\Contracts\Assurance;
use Lanyard\Contracts\HostSessions;
use Lanyard\Laravel\Hooks\FortifyTwoFactor;
use Lanyard\Laravel\Hooks\OptionalPeers;
use Lanyard\Laravel\Hooks\PasskeyVerified;
use Lanyard\Laravel\Http\Middleware\TrackHostSession;
use Lanyard\Laravel\Listeners\ReportPasswordResets;
use Lanyard\Laravel\Listeners\SignIns;
use Lanyard\Sessions\IdpSessions;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

/**
 * Laravel's own auth as Lanyard's host: its sign-in sessions behind
 * HostSessions, kept in step with the guard's sign ins and sign outs, and
 * single logout from signing out, logging out other devices and deleting
 * the person; the levels the host declares behind Assurance, from what it
 * proved; credential changes as CAEP credential-change; and hooks for
 * laravel/fortify and laravel/passkeys when they're installed. Its config,
 * migration and middleware.
 */
final class LaravelServiceProvider extends PackageServiceProvider
{
    /** The hooks: each event with its listener, and the key in lanyard-laravel.hooks that turns it off. */
    private const array HOOKS = [
        ['fortify', FortifyTwoFactor::PASSWORD_CHECKED, [FortifyTwoFactor::class, 'passwordChecked']],
        ['fortify', FortifyTwoFactor::EVENT, FortifyTwoFactor::class],
        ['passkeys', PasskeyVerified::EVENT, PasskeyVerified::class],
    ];

    /** Each optional peer's credential changes, with their listeners. */
    private const array CREDENTIAL_HOOKS = [
        [FortifyTwoFactor::PASSWORD_UPDATED, [FortifyTwoFactor::class, 'passwordUpdated']],
        [FortifyTwoFactor::FACTOR_ENABLED, [FortifyTwoFactor::class, 'factorEnabled']],
        [FortifyTwoFactor::FACTOR_CONFIRMED, [FortifyTwoFactor::class, 'factorConfirmed']],
        [FortifyTwoFactor::FACTOR_DISABLED, [FortifyTwoFactor::class, 'factorDisabled']],
        [PasskeyVerified::REGISTERED, [PasskeyVerified::class, 'registered']],
        [PasskeyVerified::DELETED, [PasskeyVerified::class, 'deleted']],
    ];

    public function configurePackage(Package $package): void
    {
        $package->name('lanyard-laravel')->hasConfigFile();
    }

    /** Unless config/lanyard.php names a class of the app's own (Lanyard binds that). */
    public function packageRegistered(): void
    {
        $this->app->bindIf(HostSessions::class, LaravelSessions::class);
        $this->app->when(LaravelSessions::class)->needs(Closure::class)->give(fn (Container $app) => fn () => $app->make(IdpSessions::class));
        $this->app->bindIf(Assurance::class, LaravelAssurance::class);
    }

    public function packageBooted(): void
    {
        $events = $this->app->make(Dispatcher::class);

        $this->migrations();
        $this->followSignIns($events);
        $this->hooks($events);
        $this->reportCredentialChanges($events);
        $this->trackHostSessions();
    }

    /** A lanyard-laravel.* config value, as it is now. */
    private function config(string $key, mixed $default = null): mixed
    {
        return $this->app->make(Repository::class)->get("lanyard-laravel.{$key}", $default);
    }

    /**
     * Run by the host's migrate, unless the host runs its own copies
     * (lanyard-laravel.run_migrations false). A copy keeps its migration's
     * name, so it takes that migration's place, also in a database that
     * already ran it.
     */
    private function migrations(): void
    {
        $migrations = __DIR__.'/../database/migrations';

        $this->publishes([$migrations => $this->app->databasePath('migrations')], 'lanyard-laravel-migrations');

        if ($this->config('run_migrations', true)) {
            $this->loadMigrationsFrom($migrations);
        }
    }

    /** SignIns is made when each event comes, from the container the events dispatcher was made with. */
    private function followSignIns(Dispatcher $events): void
    {
        $events->listen(Login::class, [SignIns::class, 'started']);
        $events->listen([Logout::class, CurrentDeviceLogout::class], [SignIns::class, 'ended']);
        $events->listen(OtherDeviceLogout::class, [SignIns::class, 'endedElsewhere']);
        $events->listen(Authenticated::class, [SignIns::class, 'authenticated']);

        $config = $this->app->make(Repository::class);
        $provider = $config->get('auth.guards.'.$config->get('lanyard.guard').'.provider');
        $model = $config->get("auth.providers.{$provider}.model");

        // The guard's Eloquent user model, as the core forgets its subjects.
        if ($config->get("auth.providers.{$provider}.driver") === 'eloquent' && is_string($model) && is_subclass_of($model, Model::class) && is_subclass_of($model, Authenticatable::class)) {
            $events->listen("eloquent.deleted: {$model}", [SignIns::class, 'userDeleted']);
        }
    }

    /**
     * A hook for each package the host has installed, unless
     * lanyard-laravel.hooks turns it off. Each hook alone names its
     * package's classes, so nothing loads them when it isn't installed.
     */
    private function hooks(Dispatcher $events): void
    {
        $peers = $this->app->make(OptionalPeers::class);

        foreach (self::HOOKS as [$name, $event, $listener]) {
            if ($this->config("hooks.{$name}", true) && $peers->installed($event)) {
                $events->listen($event, $listener);
            }
        }
    }

    /**
     * Credential changes, as CAEP credential-change to apps with a stream:
     * Laravel's PasswordReset, and each installed package's own, whatever
     * lanyard-laravel.hooks says, so turning off a sign-in hook loses no
     * signal. Anything else the host reports itself.
     */
    private function reportCredentialChanges(Dispatcher $events): void
    {
        $events->listen(PasswordReset::class, ReportPasswordResets::class);

        $peers = $this->app->make(OptionalPeers::class);

        foreach (self::CREDENTIAL_HOOKS as [$event, $listener]) {
            if ($peers->installed($event)) {
                $events->listen($event, $listener);
            }
        }
    }

    /**
     * At the end of the host's group (lanyard-laravel.middleware_group), as
     * it needs the started session, and ahead of authentication, so a
     * browser whose session is over is a guest there. Through the kernel,
     * not the router: the kernel copies its groups over the router's.
     */
    private function trackHostSessions(): void
    {
        $group = $this->config('middleware_group', 'web');

        if (! is_string($group) || $group === '') {
            return;
        }

        $this->callAfterResolving(HttpKernel::class, function (HttpKernel $kernel) use ($group) {
            $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, TrackHostSession::class);
            $kernel->appendMiddlewareToGroup($group, TrackHostSession::class);
        });
    }
}
