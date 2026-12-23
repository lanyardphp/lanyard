<?php

namespace Lanyard\Http\Responses;

use Illuminate\Http\Response;

/**
 * A full page load of a URL, for a request made by a host's Inertia page
 * (X-Inertia): such an XHR can't follow a redirect on to a client's site.
 * Inertia's own protocol, a 409 with X-Inertia-Location, without Inertia.
 *
 * @internal
 */
final class FullPageVisit
{
    public static function to(string $url): Response
    {
        return new Response('', 409, ['X-Inertia-Location' => $url]);
    }
}
