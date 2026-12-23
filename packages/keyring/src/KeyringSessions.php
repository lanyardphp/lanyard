<?php

namespace Lanyard\Keyring;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Keyring\Enums\SessionEndReason;
use Keyring\Events\LoggedOut;
use Keyring\Events\SessionsRevoked;
use Keyring\KeyringManager;
use Keyring\Login\SignIn;
use Keyring\Sessions\Sessions;
use Lanyard\Contracts\HostSessions;
use Lanyard\Sessions\HostSession;

/**
 * Keyring's sessions, by their handle, which stays the same when Keyring
 * moves a session to a new record ("remember me", a step-up, a cookie
 * session rotating). Keyring only looks a handle up among its user's own
 * sessions, so the handle Lanyard keeps is the user's ID and Keyring's
 * handle together. Keyring announces each session that ends
 * (Listeners\EndIdpSessions), and keyring:sweep the ones that timed out on
 * the database driver; isLive() is for the rest.
 *
 * @internal
 */
final readonly class KeyringSessions implements HostSessions
{
    public function __construct(
        private Sessions $sessions,
        private SignIn $signIn,
        private KeyringManager $keyring,
        private Dispatcher $events,
    ) {}

    public function current(Request $request): ?HostSession
    {
        $session = $this->sessions->current($request);

        return $session === null ? null : new HostSession(self::handle($session->userId, $this->sessions->handle($session)), $session->authenticatedAt);
    }

    /**
     * Live while Keyring still has its user signed in on it
     * (Sessions::stillSignedIn): the session, whichever record it moved to,
     * isn't ended, expired, idled out or gone (keyring:prune, a cache entry
     * that ran out); it's on Keyring's guard and its user's own; and the app
     * still lets them sign in (Keyring::allowSignInWhen). The user is loaded
     * as Keyring's guard loads them, so one who is gone or trashed fails.
     * Keyring reads the time off its own clock, Laravel's, which is
     * Lanyard's too.
     *
     * A risk lock leaves it live, as it leaves a signed-in browser: Keyring
     * checks a lock only when "remember me" signs a browser back in, and
     * that sign out reaches Lanyard as an ended session. A lock at login
     * only takes the password, so ending sessions on it would let whoever
     * has the password sign the owner out of every app. What only the
     * browser's session holds (sessions.end_on_lapse, the risk signals
     * checked on each request) Keyring judges when that browser comes back.
     *
     * The sweep and the code exchange ask this with no browser request
     * behind them, so the app's allowSignInWhen closure must answer from the
     * user alone. allowsSignIn() then never finds a verification link
     * followed (KeyringManager::allowsSignIn), which it needn't: where
     * registration hides who has an account, signing in verifies the address.
     *
     * ponytail: one user query per live IdP session per minute (the sweep);
     * batch with a HostSessions::liveOf(handles) and People::findMany() if
     * the sweep gets slow.
     */
    public function isLive(string $handle, int $now): bool
    {
        $parts = self::split($handle);

        if ($parts === null) {
            return false;
        }

        [$userId, $keyringHandle] = $parts;
        $user = $this->keyring->provider()->retrieveById($userId);

        return $user !== null && $this->sessions->stillSignedIn($user, $keyringHandle);
    }

    /** As Keyring's own sign out does: Keyring announces the session that ended, which ends its IdP session. */
    public function signOut(Request $request): void
    {
        $user = $this->signIn->out($request);

        if ($user !== null) {
            $this->events->dispatch(new LoggedOut($user));
        }
    }

    /**
     * As keyring:sign-out does: Keyring ends every session of theirs, cycles
     * their "remember me" token, distrusts their devices and cancels an
     * email change under way (Sessions::signOutEverywhere()), announces each
     * session that ended, which ends its IdP session (Listeners\EndIdpSessions),
     * and records it in their activity (SessionsRevoked). On Keyring's
     * database driver inside a transaction, it announces them once that
     * commits. A person Keyring's
     * guard can't load (gone, or trashed) has no session to end: deleting
     * them ended those.
     */
    public function signOutEverywhere(string $userId): void
    {
        $user = $this->keyring->provider()->retrieveById($userId);

        if ($user === null) {
            return;
        }

        $count = $this->sessions->because(SessionEndReason::SignedOutEverywhere, fn () => $this->sessions->signOutEverywhere($user));

        $this->events->dispatch(new SessionsRevoked($user, $count));
    }

    /**
     * The handle Lanyard knows a Keyring session by, under one of Keyring's
     * handles for it (Sessions::handles(), one per app key). Keyring's
     * handles never hold a "|", so the last one ends the user's ID (split()).
     */
    public static function handle(string $userId, string $keyringHandle): string
    {
        return "{$userId}|{$keyringHandle}";
    }

    /**
     * handle() taken apart: the user's ID and Keyring's handle, or null for
     * a handle that isn't one of handle()'s (a registry ID the adapter kept
     * before keyring 0.3, say).
     *
     * @return array{string, string}|null
     */
    private static function split(string $handle): ?array
    {
        $separator = strrpos($handle, '|');

        return $separator === false ? null : [substr($handle, 0, $separator), substr($handle, $separator + 1)];
    }
}
