<?php

namespace Lanyard\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lanyard's browser pages, next to DenyFraming (OWASP ASVS 5.0 V3.4.5 and
 * V3.4.8). Their URLs carry what the client sent (state, nonce, login_hint,
 * id_token_hint), so no request to another origin is told them in its
 * Referer: Referrer-Policy same-origin, on redirects too, since a redirect
 * passes its policy on (Fetch, HTTP-redirect fetch) and the client's
 * redirect_uri doesn't hear the authorize URL either. Same-origin rather
 * than no-referrer, since no-referrer also makes a browser send
 * "Origin: null" with the pages' own forms, which a browser without Fetch
 * Metadata would then have refused by RefuseCookielessCrossSiteRequests.
 *
 * Cross-Origin-Opener-Policy same-origin keeps a window on another site
 * that opened one of these pages from reaching into it, on pages only
 * (consent, the logout question, no access, errors): a browser also takes
 * it from a redirect, which would cut every popup sign in off from the
 * window that opened it, even one that shows no page. Set over any value
 * the middleware inside this one gave.
 */
class IsolateBrowserPages
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'same-origin');

        // A page: no Content-Type yet is HTML, which Symfony fills in as it sends it.
        $type = strtolower((string) $response->headers->get('Content-Type', 'text/html'));

        if (! $response->isRedirection() && str_starts_with($type, 'text/html')) {
            $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        }

        return $response;
    }
}
