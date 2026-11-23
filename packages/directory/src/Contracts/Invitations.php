<?php

namespace Lanyard\Directory\Contracts;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

/**
 * The invitation this browser holds, if any: what a host's registration
 * asks before letting an address make an account, and what its page can
 * say. A browser holds one from opening an invitation link until the link
 * expires, or until someone other than the invitee signs in. Asked with the
 * request, or with the browser's session where there's no request (a
 * listener).
 */
interface Invitations
{
    public function holdsInvitation(Request|Session $browser): bool;

    /** Whether it holds one sent to this address, however its case or spacing differs. */
    public function holdsInvitationFor(Request|Session $browser, string $email): bool;
}
