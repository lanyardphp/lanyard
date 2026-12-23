<?php

namespace Lanyard\Directory\Http;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Lanyard\Directory\Invitations;
use Lanyard\Http\Continuation;
use Lanyard\Http\Responses\FullPageVisit;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET {invitation}?to=…&invitee=…&signature=…: from an invitation emailed
 * to an address without an account. Registers first (the invitation is
 * what lets that address register, Invitations), then carries on to the
 * client's invite link after signing in.
 *
 * @internal
 */
final readonly class InvitationController
{
    public function __construct(private Invitations $invitations, private Repository $config, private Redirector $redirector) {}

    public function __invoke(Request $request): Response
    {
        // Back here after signing in, by a host page's XHR (Inertia): the hop
        // on to the app has to be a full page load.
        if ($request->hasHeader('X-Inertia')) {
            return FullPageVisit::to($request->fullUrl());
        }

        if ($request->user($this->config->get('lanyard.guard')) !== null) {
            Continuation::forget($request);

            return $this->redirector->away((string) $request->query('to'));
        }

        $this->invitations->accept($request);

        // This (signed) link, not the app's: the intended URL stays on this
        // site. Verifying the address on the way replaces it, so the link is
        // also kept for after a sign-in method the host asks for first.
        $this->redirector->setIntendedUrl($request->fullUrl());
        Continuation::remember($request);

        return $this->redirector->route((string) $this->config->get('lanyard-directory.registration_route'));
    }
}
