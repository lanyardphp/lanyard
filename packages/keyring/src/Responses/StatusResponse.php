<?php

namespace Lanyard\Keyring\Responses;

use Keyring\Http\Responses\StatusResponse as KeyringStatusResponse;
use Lanyard\Http\Continuation;

/**
 * Keyring's answer to an action, carrying on to a page Lanyard kept while
 * the person was still a guest (Continuation: an invitation opened before
 * registering, lanyard/directory). Keyring's own detours keep only a page
 * it sent a signed-in user away from, so it never saw this one, and this
 * one wins over Keyring's, being the one they came for:
 *
 * - once a sign-in method is added, as "continue" in the data rather than
 *   a redirect, so the page still shows the recovery codes that come with a
 *   first second factor;
 * - once the host lets someone go on without adding one
 *   ("second-factor-skipped", its own answer where a second factor is
 *   optional), as "continue" in the data too;
 * - once a new password is chosen, as the redirect.
 */
class StatusResponse extends KeyringStatusResponse
{
    private const array CARRYING_ON_AFTER = ['authenticator-added', 'second-factor-skipped', 'password-updated'];

    private const array CARRYING_ON_IN_THE_DATA = ['authenticator-added', 'second-factor-skipped'];

    public function toResponse($request)
    {
        if (! in_array($this->status, self::CARRYING_ON_AFTER, true)) {
            return parent::toResponse($request);
        }

        $continue = Continuation::pull($request);

        if ($continue === '') {
            return parent::toResponse($request);
        }

        $carryingOn = in_array($this->status, self::CARRYING_ON_IN_THE_DATA, true)
            ? new KeyringStatusResponse($this->status, [...$this->data, 'continue' => $continue], $this->redirect)
            : new KeyringStatusResponse($this->status, $this->data, $continue);

        return $carryingOn->toResponse($request);
    }
}
