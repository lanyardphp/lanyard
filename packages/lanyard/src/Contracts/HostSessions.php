<?php

namespace Lanyard\Contracts;

use Illuminate\Http\Request;
use Lanyard\Sessions\HostSession;

/**
 * The host's sign-in sessions, as Lanyard needs them: found, checked, and
 * ended the host's way. The host reports what happens to them through
 * Lanyard\Sessions\IdpSessions (moved(), ended(), everyoneSignedOut()).
 */
interface HostSessions
{
    /** The host session this browser request is signed in with, or null for a guest, or for a signed-in user it has none for (an authorize request then gets login_required). */
    public function current(Request $request): ?HostSession;

    /**
     * Whether the session behind this handle is still alive at $now: not ended, expired, idled out or gone, following it if it moved, and its user still let in.
     * Asked with no browser request behind it (the sweep, the code exchange). If it throws, the sweep reports it and asks again next time.
     */
    public function isLive(string $handle, int $now): bool;

    /** Sign this browser out the host's own way, which reports the session ended through IdpSessions. */
    public function signOut(Request $request): void;

    /**
     * Sign this person out of every host session they have, on every
     * browser, the host's way, and close its ways back in without a full
     * sign in where it has them ("remember me"): a browser finds out on its
     * next request. Each session that ends is reported through IdpSessions,
     * as when the host ends one itself, so its IdP session ends and every
     * app is told. Nothing happens for a person the host doesn't know.
     */
    public function signOutEverywhere(string $userId): void;
}
