<?php

namespace Lanyard\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * No page of the identity provider may be shown in a frame: signing in, the
 * challenge, the authorize request's own pages and the logout question are
 * what a page on another site would line its buttons up over. CSP's
 * frame-ancestors for today's browsers, X-Frame-Options for older ones.
 * Added next to any policy a response already has, which browsers
 * intersect, so nothing loosens it.
 */
class DenyFraming
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'", replace: false);

        return $response;
    }
}
