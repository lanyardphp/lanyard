<?php

namespace Lanyard\Keyring;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Keyring\Contracts\Responses\StatusResponse as StatusResponseContract;
use Keyring\Events\AuthenticatorAdded;
use Keyring\Events\AuthenticatorRemoved;
use Keyring\Events\EveryoneSignedOut;
use Keyring\Events\PasswordChanged;
use Keyring\Events\PasswordReset;
use Keyring\Events\RegisteredSessionEnded;
use Keyring\KeyringManager;
use Keyring\Login\Detours as KeyringDetours;
use Lanyard\Contracts\Assurance;
use Lanyard\Contracts\HostSessions;
use Lanyard\Contracts\People;
use Lanyard\Events\SignalReceived;
use Lanyard\Keyring\Listeners\EndIdpSessions;
use Lanyard\Keyring\Listeners\RecordInSecurityLog;
use Lanyard\Keyring\Listeners\ReportCredentialChanges;
use Lanyard\Keyring\Listeners\RequirePasswordChange;
use Lanyard\Keyring\Responses\StatusResponse;
use LogicException;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

/**
 * Keyring as Lanyard's host: its sessions, assurance and people behind
 * Lanyard's contracts, single logout from every way a Keyring session ends
 * (on any registry driver), the authorize request carried on to after
 * Keyring's detours and after a dead session, Lanyard's events in
 * Keyring's security log, each the person's and off their activity list,
 * a password change required on a reported credential compromise, and
 * Keyring's credential changes reported as CAEP credential-change.
 */
final class KeyringServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package->name('lanyard-keyring')->hasConfigFile();
    }

    /** Unless config/lanyard.php names classes of the app's own (Lanyard binds those). */
    public function packageRegistered(): void
    {
        $this->app->bindIf(HostSessions::class, KeyringSessions::class);
        $this->app->bindIf(Assurance::class, KeyringAssurance::class);
        $this->app->bindIf(People::class, KeyringPeople::class);

        // An app that binds its own extends this one.
        $this->app->bindIf(KeyringDetours::class, Detours::class);
    }

    public function packageBooted(): void
    {
        // Made when each event comes, from the container the events
        // dispatcher was made with (under Octane the boot container, not the
        // request's copy: nothing the listener holds keeps request state).
        $events = $this->app->make(Dispatcher::class);
        $events->listen(RegisteredSessionEnded::class, [EndIdpSessions::class, 'sessionEnded']);
        $events->listen(EveryoneSignedOut::class, [EndIdpSessions::class, 'everyoneSignedOut']);
        $events->subscribe(RecordInSecurityLog::class);
        $events->listen(SignalReceived::class, RequirePasswordChange::class);
        $this->reportCredentialChanges($events);

        $config = $this->app->make(Repository::class);

        // Keyring's sweep ends and announces the sessions that timed out with
        // no request to end them, and announces again an ending whose
        // announcement was lost, so each reaches Lanyard at least once. Every
        // minute, unless the app set it or turned this off; only on the
        // database driver, as on the cache driver there's nothing to sweep.
        if ($config->get('lanyard-keyring.sweep') && $config->get('keyring.sessions.driver') === 'database') {
            $config->set('keyring.sessions.sweep_every', $config->get('keyring.sessions.sweep_every') ?? '1m');
        }

        if ($config->get('lanyard-keyring.responses')) {
            $this->app->make(KeyringManager::class)->respondWith(StatusResponseContract::class, StatusResponse::class);
        }

        // Once every provider has booted, the app's own included, so an app
        // that sets either list in a provider of its own keeps Lanyard's
        // entries.
        $this->app->booted(function () use ($config) {
            $this->requireOneUserProvider($config);
            $this->addLanyardsEntriesToKeyringsLists($config);
        });
    }

    /**
     * Keyring's guard (keyring.guard), its reset broker
     * (keyring.passwords.broker) and Lanyard's guard (lanyard.guard) on one
     * user provider: Keyring's sessions, sign outs and credential changes
     * name people by their ID among Keyring's users, and Lanyard finds them
     * by that ID through its own guard, so two tables would make one
     * person's events another's. Names are resolved as Laravel's auth
     * manager resolves them (a null or missing one is the default), and the
     * providers compared by their config, so one provider under two names
     * is one.
     */
    private function requireOneUserProvider(Repository $config): void
    {
        $lanyards = $this->guardsProvider($config, $config->get('lanyard.guard'));
        $keyrings = $this->guardsProvider($config, $config->get('keyring.guard'));
        $broker = $config->get('keyring.passwords.broker') ?? $config->get('auth.defaults.passwords');
        $brokers = self::text($config->get('auth.passwords.'.self::text($broker).'.provider') ?? $config->get('auth.defaults.provider'));

        // Each with the fix that makes it agree: Lanyard's guard follows
        // Keyring's, and Keyring's broker follows them both.
        $mismatches = [
            "keyring.guard's" => [$keyrings, 'Set lanyard.guard in config/lanyard.php to Keyring\'s guard (keyring.guard).'],
            "Keyring's password broker's" => [$brokers, sprintf(
                'Set keyring.passwords.broker to a broker in config/auth.php whose provider is "%s", or that broker\'s provider to "%s".',
                $lanyards, $lanyards,
            )],
        ];

        foreach ($mismatches as $what => [$provider, $fix]) {
            if ($config->get("auth.providers.{$provider}") !== $config->get("auth.providers.{$lanyards}")) {
                throw new LogicException(sprintf(
                    'lanyard/keyring needs Keyring\'s guard, its password broker and Lanyard\'s guard on one user provider, and %s ("%s") isn\'t lanyard.guard\'s ("%s"). %s',
                    $what, $provider, $lanyards, $fix,
                ));
            }
        }
    }

    /** The provider's name, as AuthManager finds a guard's: a null guard is the default, and a guard without one has the default provider. */
    private function guardsProvider(Repository $config, mixed $guard): string
    {
        $guard ??= $config->get('auth.defaults.guard');

        return self::text($config->get('auth.guards.'.self::text($guard).'.provider') ?? $config->get('auth.defaults.provider'));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** Keyring's credential changes, as CAEP credential-change to apps with a stream. */
    private function reportCredentialChanges(Dispatcher $events): void
    {
        $events->listen([PasswordChanged::class, PasswordReset::class], [ReportCredentialChanges::class, 'passwordChanged']);
        $events->listen(AuthenticatorAdded::class, [ReportCredentialChanges::class, 'authenticatorAdded']);
        $events->listen(AuthenticatorRemoved::class, [ReportCredentialChanges::class, 'authenticatorRemoved']);
    }

    /**
     * Each once, since a cached config already has them (config:cache boots
     * the providers before it writes the file):
     *
     * - Lanyard's log types in security_log.unlisted, pushed as Keyring's
     *   docs have a package add its types: the entries are the person's,
     *   but off their activity list.
     * - The authorize route in sessions.continue_as_guest: a dead session
     *   met there is asked for again as a guest instead of going to the
     *   login page, so prompt=none gets login_required with no URL saved for
     *   the next sign in to come back to, and anyone else signs in with the
     *   request kept for afterwards. Keyring ignores the whole list for one
     *   entry that isn't a non-empty string (explode(',', '') gives ['']),
     *   so those entries are dropped.
     */
    private function addLanyardsEntriesToKeyringsLists(Repository $config): void
    {
        foreach (RecordInSecurityLog::TYPES as $type) {
            $this->pushOnce($config, 'keyring.security_log.unlisted', $type);
        }

        $config->set('keyring.sessions.continue_as_guest', array_values(array_filter(
            (array) $config->get('keyring.sessions.continue_as_guest'),
            fn (mixed $route) => is_string($route) && $route !== '',
        )));
        $this->pushOnce($config, 'keyring.sessions.continue_as_guest', 'lanyard.authorize');
    }

    private function pushOnce(Repository $config, string $key, string $value): void
    {
        if (! in_array($value, (array) $config->get($key), true)) {
            $config->push($key, $value);
        }
    }
}
