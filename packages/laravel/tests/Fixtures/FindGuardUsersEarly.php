<?php

namespace Lanyard\Laravel\Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A host middleware ahead of TrackHostSession in the web group, which finds
 * the user of each guard named in the testing.find_early config (to share
 * with its views, say): each guard then keeps its user for the request.
 */
final class FindGuardUsersEarly
{
    public function handle(Request $request, Closure $next): Response
    {
        foreach ((array) config('testing.find_early', []) as $guard) {
            Auth::guard(is_string($guard) ? $guard : null)->user();
        }

        return $next($request);
    }
}
