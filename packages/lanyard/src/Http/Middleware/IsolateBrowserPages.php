<?php

namespace Lanyard\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lanyard's browser pages, next to DenyFraming (OWASP ASVS 5.0 V3.4.5 and
 * V3.4.8). Their URLs carry what the client sent (state, nonce, login_hint,
 * id_token_hint), so no request to another origin is told them in its
 * Referer: Referrer-Policy same-origin, which a redirect passes on too
 * (Fetch, HTTP-redirect fetch), so the client's redirect_uri doesn't hear
 * the authorize URL either. Same-origin rather than no-referrer, since
 * no-referrer also makes a browser send "Origin: null" with the pages' own
 * forms, which a browser without Fetch Metadata would then have refused by
 * RefuseCookielessCrossSiteRequests. Cross-Origin-Opener-Policy same-origin
 * keeps a window on another site that opened one of these pages from
 * reaching into it. Set over any value a response already has.
 */
class IsolateBrowserPages
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        return $response;
    }
}
