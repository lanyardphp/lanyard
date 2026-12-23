<?php

namespace Lanyard\Keyring\Listeners;

use Keyring\Events\EveryoneSignedOut;
use Keyring\Events\RegisteredSessionEnded;
use Lanyard\Keyring\KeyringSessions;
use Lanyard\Sessions\IdpSessions;

/**
 * Every Keyring session that ends, however it ends and on either registry
 * driver, ends its IdP session: signing out (the app's own Auth::logout()
 * included), "end session", "sign out everywhere else", a revoked device,
 * the session and device limits, a password change or reset, an email
 * change, risk, deleting the user, keyring:sign-out, the session middleware
 * finding it over, and keyring:sweep.
 *
 * The app's own Auth::logout() reaches Keyring only while the session still
 * holds Keyring's record: a logout route that invalidates or flushes the
 * session first leaves the record live, so nothing is announced, neither
 * sweep ends it, and the IdP session lives on until the Keyring session
 * idles out. Call Auth::logout() before invalidating, as Breeze and Fortify
 * do, or sign out through Keyring.
 *
 * Synchronous, so the tokens are revoked by the time the sign out answers.
 * If this throws, Keyring reports it and the sign out goes on; on the
 * database driver keyring:sweep announces the session again (announced_at),
 * and lanyard:sweep ends it either way. Keyring may announce a session more
 * than once; an IdP session that ended already is left as it is.
 *
 * @internal
 */
final readonly class EndIdpSessions
{
    public function __construct(private IdpSessions $sessions) {}

    /** Under each of its handles (one per app key), so one Lanyard kept before APP_KEY was rotated still matches. */
    public function sessionEnded(RegisteredSessionEnded $event): void
    {
        $this->sessions->ended(array_map(fn (string $handle) => KeyringSessions::handle($event->userId, $handle), $event->handles));
    }

    /** Every session that signed in up to $at, a cut-off on sign-in time: one that signed in since is still good. */
    public function everyoneSignedOut(EveryoneSignedOut $event): void
    {
        $this->sessions->everyoneSignedOut($event->at);
    }
}
