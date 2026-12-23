<?php

namespace Lanyard\Http;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

/**
 * Where someone was going when they had to go elsewhere first, kept before
 * the host knows who they are (an invitation, opened before registering and
 * signing in). A host page with no way back hands the URL back, once, when
 * it's done.
 *
 * @internal
 */
final class Continuation
{
    private const string SESSION_KEY = 'lanyard.continuation';

    public static function remember(Request $request): void
    {
        $request->session()->put(self::SESSION_KEY, $request->fullUrl());
    }

    /**
     * It was reached another way, or whoever signed in isn't the person it
     * was kept for. A listener, which has no request, gives the session.
     */
    public static function forget(Request|Session $browser): void
    {
        $session = $browser instanceof Request ? $browser->session() : $browser;

        $session->forget(self::SESSION_KEY);
    }

    /** The URL to carry on to, or '' when there's none. */
    public static function pull(Request $request): string
    {
        $url = $request->session()->pull(self::SESSION_KEY);

        return is_string($url) ? $url : '';
    }
}
