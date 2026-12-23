<?php

namespace Lanyard\Directory\Listeners;

use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Session\SessionManager;
use Lanyard\Directory\Invitations;
use Lanyard\Http\Continuation;

/**
 * An invitation opened in this browser carries on only for the person it
 * was sent to. When anyone else signs in with Lanyard's guard (on a shared
 * browser, say), it goes: the continuation, the invitation held for
 * registering, and the intended URL when that's the invitation link, so
 * their sign in isn't carried on to the inviting app. The invitee is the
 * account whose email address the invitation was sent to.
 *
 * Made for each event, from the container the events dispatcher was made
 * with (under Octane the boot container): nothing here keeps request state,
 * and the browser's session is the store the session manager gives the
 * guard.
 *
 * @internal
 */
final readonly class ForgetSomeoneElsesInvitation
{
    public function __construct(
        private Invitations $invitations,
        private SessionManager $session,
        private UrlGenerator $urls,
        private Repository $config,
    ) {}

    public function handle(Login $event): void
    {
        $session = $this->session->driver();

        if ($event->guard !== $this->config->get('lanyard.guard') || $this->isInvitee($event->user, $session)) {
            return;
        }

        Continuation::forget($session);
        $this->invitations->forget($session);

        if ($this->intendsTheInvitation($session)) {
            $session->forget('url.intended');
        }
    }

    private function isInvitee(Authenticatable $user, Session $session): bool
    {
        $email = data_get($user, 'email');

        return is_string($email) && $this->invitations->holdsInvitationFor($session, $email);
    }

    private function intendsTheInvitation(Session $session): bool
    {
        $intended = $session->get('url.intended');

        return is_string($intended) && str_starts_with($intended, $this->urls->route('lanyard.directory.invitation').'?');
    }
}
