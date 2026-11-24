<?php

namespace Lanyard\Laravel\Http\Middleware;

use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Lanyard\Laravel\LaravelSessions;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a signed-in browser's host session in step with the guard, on each
 * request in the host's group (lanyard-laravel.middleware_group): marks it
 * seen; gives a session to a browser signed in before the adapter was
 * installed, which claims no password nobody saw; and signs out a browser
 * whose session is over (ended elsewhere, idled out or gone), even where the
 * host doesn't use Laravel's auth.session, so the host and Lanyard agree on
 * who is signed in. A browser whose session is someone else's (the guard's
 * user changed without a sign in) is left alone, and Lanyard treats it as
 * no session, and a password confirmed there counts for nobody. After the request, a password the host confirmed in it counts
 * from then (LaravelSessions::handled()).
 */
final readonly class TrackHostSession
{
    public function __construct(private LaravelSessions $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $this->keepInStep($request->session());
        $response = $next($request);
        $this->sessions->handled($request->session());

        return $response;
    }

    private function keepInStep(Session $session): void
    {
        $guard = $this->sessions->guard();
        $user = $guard->user();

        if ($user === null) {
            return;
        }

        $handle = $this->sessions->handleIn($session);

        if ($handle === null) {
            $this->sessions->start($session, $user, passwordVerifiedAt: null);

            return;
        }

        $hostSession = $this->sessions->live($handle);

        // As auth.session signs a browser out: the person's "remember me"
        // token stays, so their other browsers keep theirs.
        if ($hostSession === null) {
            $guard->logoutCurrentDevice();
            $session->invalidate();
            $session->regenerateToken();

            return;
        }

        // A password confirmed since the last request, outside the group,
        // while the session is someone else's counts for nobody.
        if ($hostSession->isOf($user)) {
            $this->sessions->seen($session, $hostSession);
        } else {
            $this->sessions->notCounted($session);
        }
    }
}
