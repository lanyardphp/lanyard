<?php

namespace Lanyard\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Refuses, before the session starts, a request from another site whose
 * answer could replace the browser's SameSite=Lax session cookie: a new
 * session's cookie would sign that browser out of the IdP while its host
 * session, and every app's session tied to it, lives on. Lanyard's provider
 * puts it in front of the host's session (lanyard.cross_site_refusal), since
 * the IdP's cookie is the host's.
 *
 * On the host's own pages that is any request by another method than GET,
 * since a navigation by one (a posted form) both arrives without the cookie
 * and may set one (RFC 6265bis 5.7 drops a Lax cookie set by a cross-site
 * frame or subresource): images, frames and fetches from other sites
 * still reach them. Such a POST could never pass the CSRF check anyway;
 * the host's own cross-site posts (its form_post callbacks) go in "except".
 * On Lanyard's own pages anything but a top-level GET navigation is
 * refused, as they may not be framed and answer no CORS. The two endpoints
 * other sites post to, authorize and logout, are outside the web group.
 */
class RefuseCookielessCrossSiteRequests
{
    public function __construct(private readonly Repository $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        $excepted = $request->is(...(array) $this->config->get('lanyard.cross_site_refusal.except'));

        if (! $excepted && $this->mayReplaceOurCookie($request)) {
            throw new HttpException(403, 'This page doesn’t take requests from other sites.');
        }

        return $next($request);
    }

    private function mayReplaceOurCookie(Request $request): bool
    {
        return match ($request->headers->get('Sec-Fetch-Site')) {
            'cross-site' => $request->routeIs('lanyard.*') ? ! $this->isTopLevelGetNavigation($request) : $request->getRealMethod() !== 'GET',
            // A browser without Fetch Metadata still sends Origin with a form it posts.
            null => $this->comesFromAnotherHost($request),
            default => false,
        };
    }

    private function isTopLevelGetNavigation(Request $request): bool
    {
        return $request->getRealMethod() === 'GET'
            && $request->headers->get('Sec-Fetch-Mode') === 'navigate'
            && $request->headers->get('Sec-Fetch-Dest') === 'document';
    }

    private function comesFromAnotherHost(Request $request): bool
    {
        $origin = $request->headers->get('Origin');

        return $origin !== null && parse_url($origin, PHP_URL_HOST) !== $request->getHost();
    }
}
