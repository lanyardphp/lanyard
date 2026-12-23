<?php

namespace Lanyard\Directory;

use DateInterval;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Lanyard\Directory\Contracts\Invitations as InvitationsContract;
use Lanyard\Security\Secrets;
use Psr\Clock\ClockInterface;

/**
 * An invitation is a signed link, like the one an invite emails to an
 * address without an account. It names the address only by a MAC of it
 * under Lanyard's secrets, so the address isn't in any URL or log, nor can
 * it be confirmed there by hashing a guess. Opening it keeps the invitation
 * in the session until the link expires, or until someone other than the
 * invitee signs in (ForgetSomeoneElsesInvitation). The host still has the
 * address verified before anyone can sign in with it.
 */
final readonly class Invitations implements InvitationsContract
{
    public const int DAYS = 7;

    private const string SESSION_KEY = 'lanyard.directory.invitation';

    /** @internal the container builds it */
    public function __construct(private UrlGenerator $urls, private ClockInterface $clock, private Secrets $secrets) {}

    /** A link inviting the address, which carries on to $to once they're signed in. */
    public function link(string $email, string $to): string
    {
        return $this->urls->temporarySignedRoute('lanyard.directory.invitation', $this->clock->now()->add(new DateInterval('P'.self::DAYS.'D')), [
            'to' => $to,
            'invitee' => $this->secrets->sign(Secrets::INVITATIONS, self::normalised($email)),
        ]);
    }

    /** Keep the invitation of an opened link, once its signature has been checked. */
    public function accept(Request $request): void
    {
        $request->session()->put(self::SESSION_KEY, [
            'invitee' => $request->query('invitee'),
            'expires' => $request->integer('expires'),
        ]);
    }

    public function holdsInvitation(Request|Session $browser): bool
    {
        return $this->invitee($browser) !== '';
    }

    public function holdsInvitationFor(Request|Session $browser, string $email): bool
    {
        return $this->secrets->verify(Secrets::INVITATIONS, self::normalised($email), $this->invitee($browser));
    }

    /** Someone other than the invitee signed in: the invitation isn't theirs to register with. */
    public function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    /** The invited address as the link named it (its MAC), or '' without an invitation that's still good. */
    private function invitee(Request|Session $browser): string
    {
        $session = $browser instanceof Request ? $browser->session() : $browser;
        $invitation = $session->get(self::SESSION_KEY);

        if (! is_array($invitation) || ! is_string($invitation['invitee']) || $invitation['expires'] <= $this->clock->now()->getTimestamp()) {
            return '';
        }

        return $invitation['invitee'];
    }

    private static function normalised(string $email): string
    {
        return Str::lower(trim($email));
    }
}
