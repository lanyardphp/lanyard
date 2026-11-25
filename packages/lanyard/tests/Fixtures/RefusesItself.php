<?php

namespace Lanyard\Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Host middleware that answers a request itself, as the CSRF check does with its 419. */
final class RefusesItself
{
    public function handle(Request $request, Closure $next): Response
    {
        return new Response('Page expired', 419, ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
