<?php

namespace Lanyard\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every answer of Lanyard's is to be read as the type it says it is
 * (X-Content-Type-Options: nosniff, OWASP ASVS 5.0 V3.4.4): a JSON answer
 * that repeats something the requester sent is never sniffed into a page
 * or a script. On every route of Lanyard's, the browser pages included.
 */
class NoSniff
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
