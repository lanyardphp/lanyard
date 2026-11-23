<?php

namespace Lanyard\Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A host's own middleware in its web group, answering before Lanyard's
 * authorize controller runs, as Keyring's enrollment gate does: what it
 * answers is config('host_gate').
 */
final class HostGate
{
    public const string ENROLL_PATH = '/enroll';

    public function handle(Request $request, Closure $next): Response
    {
        return match (config('host_gate')) {
            'enroll' => redirect(self::ENROLL_PATH)->withCookie(cookie('host_rotated', 'yes')),
            'same-request' => redirect($request->fullUrl()),
            'forbidden' => response('Not for you.', 403),
            default => $next($request),
        };
    }
}
