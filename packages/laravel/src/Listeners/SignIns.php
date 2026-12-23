<?php

namespace Lanyard\Laravel\Listeners;

use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Session\SessionManager;
use Lanyard\Laravel\LaravelSessions;
use Lanyard\Laravel\Proofs;
use Lanyard\Sessions\IdpSessions;
use SensitiveParameter;

/**
 * The guard's sign ins and sign outs (lanyard.guard), as host sessions and
 * the IdP sessions on them: signing in starts a session in this browser
 * (ending the one it had), signing out ends it, logging out other devices
 * ends every other session of that person's, and deleting the person ends
 * all of theirs, at once. Lanyard hears another browser's session end by
 * the hash of its handle, as only that browser keeps the handle itself.
 *
 * Made for each event, from the container the events dispatcher was made
 * with (under Octane the boot container): nothing here keeps request state,
 * and the browser's session is the store the session manager gives the
 * guard.
 *
 * @internal
 */
final readonly class SignIns
{
    public function __construct(
        private LaravelSessions $sessions,
        private Proofs $proofs,
        private IdpSessions $idpSessions,
        private SessionManager $session,
        private Repository $config,
    ) {}

    /**
     * The sign in proved the password, unless it's a "remember me" resume
     * or something proved in its place (a passkey), and whatever Proofs
     * held for it. The password counts from when it was checked, which
     * Fortify's challenge may have done in an earlier request. The Login
     * doesn't say whether a password was checked, so a host's user switching
     * signs in quietly (no Login), or the user it switches to gets a session
     * claiming one; switching back to the session's owner claims none
     * (LaravelSessions::start()).
     */
    public function started(Login $event): void
    {
        if (! $this->isLanyardsGuard($event->guard)) {
            return;
        }

        $session = $this->session->driver();
        $replaced = $this->sessions->handleIn($session);
        [$held, $passwordCheckedAt] = $this->proofs->takeHeldFor($event->user);
        $passwordVerifiedAt = $this->sessions->guard()->viaRemember() ? null : $passwordCheckedAt;

        $this->sessions->start($session, $event->user, $passwordVerifiedAt, $held);

        if ($replaced !== null) {
            $this->endHere($replaced);
        }
    }

    /**
     * Signing out, or Laravel's own auth.session or TrackHostSession signing
     * this browser out (CurrentDeviceLogout). A session that ended already
     * stays as it is.
     */
    public function ended(Logout|CurrentDeviceLogout $event): void
    {
        if (! $this->isLanyardsGuard($event->guard)) {
            return;
        }

        $handle = $this->sessions->pullHandle($this->session->driver());

        if ($handle !== null) {
            $this->endHere($handle);
        }
    }

    /** Those browsers are signed out of the host too, on their next request (TrackHostSession), whether or not the host uses auth.session. */
    public function endedElsewhere(OtherDeviceLogout $event): void
    {
        if (! $this->isLanyardsGuard($event->guard)) {
            return;
        }

        $userId = (string) $event->user->getAuthIdentifier();
        $here = $this->sessions->handleIn($this->session->driver());

        $this->idpSessions->endedByHash($this->sessions->endEveryOf($userId, exceptHandle: $here));
    }

    /** Anyone on any guard in this browser, so a password confirmed while it isn't the session's owner counts for nobody (LaravelSessions::authenticated()). */
    public function authenticated(Authenticated $event): void
    {
        $this->sessions->authenticated($this->session->driver(), $event->guard, $event->user);
    }

    /**
     * A soft delete too, so a trashed person is signed out everywhere; their
     * subjects stay until a force delete (the core's ForgetDeletedUsers).
     * The model's event comes for any connection or table, so only for a
     * record of the guard's provider (LaravelSessions::isGuards()).
     */
    public function userDeleted(Authenticatable $user): void
    {
        if (! $this->sessions->isGuards($user)) {
            return;
        }

        $this->idpSessions->endedByHash($this->sessions->endEveryOf((string) $user->getAuthIdentifier()));
    }

    private function endHere(#[SensitiveParameter] string $handle): void
    {
        $this->sessions->end($handle);
        $this->idpSessions->ended([$handle]);
    }

    private function isLanyardsGuard(string $guard): bool
    {
        return $guard === $this->config->get('lanyard.guard');
    }
}
