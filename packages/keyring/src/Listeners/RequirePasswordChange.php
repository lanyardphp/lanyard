<?php

namespace Lanyard\Keyring\Listeners;

use Illuminate\Database\Eloquent\Model;
use Keyring\KeyringManager;
use Lanyard\Contracts\People;
use Lanyard\Events\SignalReceived;
use Lanyard\Signals\Effects;

/**
 * A sender reported the person's credential compromised (handoff 4, assumed
 * choice 33): Lanyard has signed them out everywhere, and Keyring now holds
 * them until the password changes. The hold doesn't refuse the reported
 * password: it still signs in (with the account's second factor, if it has
 * one), and every page then sends whoever signed in to choose a new one, so
 * on an account without a second factor whoever has the password and signs
 * in first keeps it. Keyring 0.3 gives the adapter no way to refuse a
 * password outright. In the transaction that accepts the signal, so a hold
 * that fails takes the sign-out back and the sender sends again.
 */
final readonly class RequirePasswordChange
{
    public function __construct(private KeyringManager $keyring, private People $people) {}

    public function handle(SignalReceived $event): void
    {
        if ($event->eventType !== Effects::CREDENTIAL_COMPROMISE || $event->userId === null) {
            return;
        }

        $person = $this->people->find($event->userId);

        if ($person instanceof Model) {
            $this->keyring->requirePasswordChange($person, "A credential compromise reported by {$event->issuer}.");
        }
    }
}
