<?php

namespace Lanyard\Keyring;

use Illuminate\Http\Request;
use Keyring\Factors\EmailCode;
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
 *
 * Adding an emailed code doesn't hand the page back either: the code is a
 * step at sign in, never a second factor, so it meets no requirement anyone
 * was sent to enroll for, and carrying on would only send them back (and
 * reload the page under the message that it was added). The page waits for
 * the method that does.
 */
class Detours extends KeyringDetours
{
    public function pull(Request $request, string $key): ?string
    {
        if ($key === self::ENROLLMENT && $request->route('factor') === EmailCode::KEY) {
            return null;
        }

        return parent::pull($request, $key);
    }

    protected function put(Request $request, string $key, string $url): void
    {
        if (SilentRequests::isSilent(Request::create($url))) {
            return;
        }

        parent::put($request, $key, $url);
    }
}
