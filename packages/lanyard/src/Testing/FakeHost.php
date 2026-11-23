<?php

namespace Lanyard\Testing;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Str;
use Lanyard\Assurance\AcrLevels;
use Lanyard\Assurance\AssuranceRequirement;
use Lanyard\Assurance\AuthenticationContext;
use Lanyard\Contracts\Assurance;
use Lanyard\Contracts\HostSessions;
use Lanyard\Sessions\HostSession;
use Lanyard\Sessions\IdpSessions;
use LogicException;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * A host for tests: sign-in sessions, assurance and step-up kept in memory,
 * with levels deliberately unlike Keyring's (low, high), so a suite that
 * passes on it proves Lanyard assumes no host's names. Its sessions live on
 * a singleton, so it is for tests only: a long-lived process would share
 * them between requests. Its sign ins outside a request go into the session
 * store the test's requests then use.
 */
final class FakeHost implements Assurance, HostSessions
{
    public const string LOGIN_PATH = '/fake-host/login';

    public const string STEP_UP_PATH = '/fake-host/step-up';

    private const string SESSION_KEY = 'fake_host.handle';

    /** @var array<string, array{acr: string, amr: list<string>, authTime: int, authenticatedAt: int, live: bool, userId: string}> by handle */
    private array $sessions = [];

    /** @param  (Closure(): IdpSessions)|null  $idpSessions  made when needed, as IdpSessions asks this host about its sessions; FakeHostServiceProvider gives it */
    public function __construct(
        private readonly Factory $auth,
        private readonly Repository $config,
        private readonly ClockInterface $clock,
        private readonly Redirector $redirector,
        private readonly SessionManager $session,
        private readonly ?Closure $idpSessions = null,
    ) {}

    /** A browser whose session signOutEverywhere() took is signed out, as a host's middleware signs out a browser on its next request. */
    public function current(Request $request): ?HostSession
    {
        $handle = $request->session()->get(self::SESSION_KEY);

        if (! is_string($handle)) {
            return null;
        }

        if (! isset($this->sessions[$handle])) {
            $this->guard()->logout();
            $request->session()->forget(self::SESSION_KEY);

            return null;
        }

        return new HostSession($handle, $this->sessions[$handle]['authenticatedAt']);
    }

    public function isLive(string $handle, int $now): bool
    {
        return ($this->sessions[$handle]['live'] ?? false) === true;
    }

    public function signOut(Request $request): void
    {
        $handle = $this->currentHandle();

        $this->guard()->logout();
        $request->session()->forget(self::SESSION_KEY);

        $this->sessions[$handle]['live'] = false;
        $this->idpSessions()->ended([$handle]);
    }

    /** Every session of the person's goes, and says so. */
    public function signOutEverywhere(string $userId): void
    {
        $handles = array_keys(array_filter($this->sessions, fn (array $session) => $session['userId'] === $userId));
        $this->sessions = array_diff_key($this->sessions, array_flip($handles));

        $this->idpSessions()->ended($handles);
    }

    public function context(Request $request, AssuranceRequirement $requirement): AuthenticationContext
    {
        $session = $this->sessions[$this->currentHandle()];

        return new AuthenticationContext($session['acr'], $session['amr'], $session['authTime']);
    }

    public function stepUp(Request $request, AssuranceRequirement $requirement): ?Response
    {
        if ($this->meets($request, $requirement)) {
            return null;
        }

        $this->redirector->setIntendedUrl($request->fullUrl());

        return $this->redirector->to(self::STEP_UP_PATH);
    }

    public function meets(Request $request, AssuranceRequirement $requirement): bool
    {
        $session = $this->sessions[$this->currentHandle()];
        $fresh = $session['authTime'] >= ($requirement->verifiedSince ?? 0);

        return $fresh && AcrLevels::of($this)->meets($session['acr'], $requirement->acr);
    }

    public function levels(): array
    {
        return ['low', 'high'];
    }

    /** @param  list<string>  $amr */
    public function signIn(Authenticatable $user, string $acr = 'low', array $amr = ['pwd']): void
    {
        $handle = Str::random(40);
        $now = $this->clock->now()->getTimestamp();

        $this->sessions[$handle] = ['acr' => $acr, 'amr' => $amr, 'authTime' => $now, 'authenticatedAt' => $now, 'live' => true, 'userId' => (string) $user->getAuthIdentifier()];

        $this->guard()->login($user);
        $this->store()->put(self::SESSION_KEY, $handle);
    }

    /** The person answered the step-up page: verified again, just now, at this level. */
    public function raise(string $acr): void
    {
        $handle = $this->currentHandle();

        $this->sessions[$handle] = [...$this->sessions[$handle], 'acr' => $acr, 'authTime' => $this->clock->now()->getTimestamp()];
    }

    /** The session moved to a new handle, as a host's session may on a step-up or a "remember me" resume. */
    public function move(): void
    {
        $from = $this->currentHandle();
        $to = Str::random(40);

        $this->sessions[$to] = $this->sessions[$from];
        unset($this->sessions[$from]);
        $this->store()->put(self::SESSION_KEY, $to);

        $this->idpSessions()->moved($from, $to);
    }

    /** The host ended the session itself (an admin revoked it, say), and said so. */
    public function endTheHostsWay(): void
    {
        $handle = $this->currentHandle();

        $this->sessions[$handle]['live'] = false;
        $this->idpSessions()->ended([$handle]);
    }

    /** The session is over (idled out, expired), and nothing said so: only the sweep notices. */
    public function lapse(): void
    {
        $this->sessions[$this->currentHandle()]['live'] = false;
    }

    private function currentHandle(): string
    {
        $handle = $this->store()->get(self::SESSION_KEY);

        return is_string($handle) && isset($this->sessions[$handle]) ? $handle : throw new LogicException('Nobody is signed in to the fake host.');
    }

    private function idpSessions(): IdpSessions
    {
        if ($this->idpSessions === null) {
            throw new LogicException('The fake host tells Lanyard about its sessions once FakeHostServiceProvider is registered.');
        }

        return ($this->idpSessions)();
    }

    private function guard(): StatefulGuard
    {
        $guard = $this->auth->guard($this->config->get('lanyard.guard'));

        return $guard instanceof StatefulGuard ? $guard : throw new LogicException('The fake host signs people in with a stateful guard (lanyard.guard).');
    }

    /** The session store, the same one a request's session() is. */
    private function store(): Session
    {
        return $this->session->driver();
    }
}
