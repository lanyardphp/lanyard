<?php

namespace Lanyard\Keyring;

use Illuminate\Http\Request;
use Keyring\Login\Detours as KeyringDetours;
use Lanyard\Authorization\SilentRequests;

/**
 * Keyring's detours (the page someone was going to when Keyring sent them
 * to add a sign-in method or choose a new password), never keeping a
 * prompt=none authorize request: its client gets an error instead of the
 * page (AnswerSilentRequests), so carrying on to it later would answer a
 * request nobody is waiting for. A page kept before it stays.
 *
 * The URL is checked, not the request: on Keyring's confirm page the
 * request is the confirm page, and the URL the page it was for.
 */
class Detours extends KeyringDetours
{
    protected function put(Request $request, string $key, string $url): void
    {
        if (SilentRequests::isSilent(Request::create($url))) {
            return;
        }

        parent::put($request, $key, $url);
    }
}
