<?php

namespace Lanyard\Connect\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Http\Request;
use Lanyard\Connect\SsoSessions;
use Symfony\Component\HttpFoundation\Response;

/**
 * A session signed in through a provider is over once a back-channel logout
 * ended its provider session, even if a request in flight wrote it back, and
 * on a session driver nothing can be deleted from. One local query; the
 * provider is never called per request. Sessions signed in any other way,
 * and requests without a session (a bearer-token API), are left alone.
 */
class EnsureSsoSessionIsLive
{
    public function __construct(private readonly SsoSessions $sessions, private readonly Factory $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $session = $request->session();
        $guard = $this->auth->guard();

        if ($session->has('oidc.claims') && $guard->check() && ! $this->sessions->isLive($session)) {
            $guard->logout();
            $session->invalidate();
            $session->regenerateToken();
        }

        return $next($request);
    }
}
