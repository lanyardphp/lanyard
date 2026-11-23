<?php

namespace Lanyard\Directory\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Notifications\Dispatcher as Notifications;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Queue\InteractsWithQueue;
use Lanyard\Clients\Clients;
use Lanyard\Contracts\People;
use Lanyard\Directory\Invitations;
use Lanyard\Directory\Notifications\DirectoryInvitation;

/**
 * Emails an invitation from a client: to an account holder, straight to the
 * invite link; to an address without an account, by way of registering
 * (a signed IdP link, so it can't be bent into an open redirect, and the
 * invitation that lets only that address register). InvitesController
 * dispatches it only for someone who could sign in to the client.
 *
 * Encrypted on the queue: the address is in its payload, and invitations
 * keep it out of every URL and log. A failed send is tried again, and a
 * second email is the lesser harm next to an invitation that never comes.
 */
final class SendDirectoryInvite implements ShouldBeEncrypted, ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> seconds before the second attempt, the third */
    public array $backoff = [60, 300];

    public function __construct(
        public readonly string $clientId,
        public readonly string $email,
        public readonly string $inviteUrl,
    ) {}

    public function handle(Clients $clients, People $people, Invitations $invitations, Notifications $notifications): void
    {
        $client = $clients->find($this->clientId);

        if ($client === null) {
            return;
        }

        $person = $people->findByLogin($this->email);

        if ($person === null) {
            $register = $invitations->link($this->email, $this->inviteUrl);
            $notifications->send($this->byEmail(), new DirectoryInvitation($client->name, $register, hasAccount: false));

            return;
        }

        $invitation = new DirectoryInvitation($client->name, $this->inviteUrl, hasAccount: true);

        method_exists($person, 'notify')
            ? $person->notify($invitation)
            : $notifications->send($this->byEmail(), $invitation);
    }

    private function byEmail(): AnonymousNotifiable
    {
        return (new AnonymousNotifiable)->route('mail', $this->email);
    }
}
