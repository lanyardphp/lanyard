<?php

namespace Lanyard\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lanyard's browser pages, next to DenyFraming and NoSniff (OWASP ASVS 5.0
 * V3.4.5). Their URLs carry what the client sent (state, nonce, login_hint,
 * id_token_hint), so no request to another origin is told them in its
 * Referer: Referrer-Policy same-origin, on redirects too, since a redirect
 * passes its policy on (Fetch, HTTP-redirect fetch) and the client's
 * redirect_uri doesn't hear the authorize URL either. Same-origin rather
 * than no-referrer, since no-referrer also makes a browser send
 * "Origin: null" with the pages' own forms, which a browser without Fetch
 * Metadata would then have refused by RefuseCookielessCrossSiteRequests.
 * Set over any value the middleware inside this one gave.
 *
 * No Cross-Origin-Opener-Policy: every page of these (consent, no access,
 * the logout question, errors) can be shown inside a popup a client opened
 * to sign in or out (oidc-client-ts signinPopup and signoutPopup, MSAL
 * loginPopup), and COOP same-origin on any of them moves the popup to a
 * new browsing context group, so the client's callback finds
 * window.opener null and the sign in never finishes. same-origin-allow-popups
 * doesn't help, as it only governs the window that opens popups.
 *
 * @internal
 */
class IsolateBrowserPages
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }
}
