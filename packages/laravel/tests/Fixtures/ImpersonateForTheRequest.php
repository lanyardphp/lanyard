<?php

namespace Lanyard\Laravel\Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** A host's impersonation for one request: the user named by ?as on the guard, and the original put back on the way out. */
final class ImpersonateForTheRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        $original = $guard->user();
        $guard->setUser(User::query()->findOrFail($request->string('as')->toString()));
        $response = $next($request);

        if ($original !== null) {
            $guard->setUser($original);
        }

        return $response;
    }
}
