<?php

namespace Lanyard\Laravel\Hooks;

use Illuminate\Contracts\Auth\Authenticatable;
use Lanyard\Laravel\LaravelSessions;
use Lanyard\Laravel\Proof;
use Lanyard\Laravel\Proofs;
use Lanyard\SecurityEvents\SecurityEvents;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified as Verified;

/**
 * laravel/passkeys (0.3, which Fortify's passkeys use too) records a passkey
 * sign in or confirmation in the password's place. Its PasskeyVerified
 * comes once the key's assertion checks out: before the guard's Login when
 * signing in, and before it marks the password confirmed when confirming.
 * It always asks for user verification, so a passkey is two factors (aal2
 * on its own); it's hwk when the key reported it can't be backed up
 * (backupEligible false), swk otherwise; and never attested, since the
 * package accepts no attestation but "none", so never aal3.
 *
 * And a passkey registered or deleted, as CAEP credential-change (create or
 * delete) to apps with a stream: fido2-platform for a key that said it's
 * built in (the internal transport), fido2-roaming otherwise.
 *
 * Each only for the guard's people (LaravelSessions::isGuards(), which
 * Proofs asks too): passkeys.guard may be another guard, whose table's
 * IDs may be the guard's people's too.
 */
final readonly class PasskeyVerified
{
    public const string EVENT = Verified::class;

    public const string REGISTERED = PasskeyRegistered::class;

    public const string DELETED = PasskeyDeleted::class;

    /** @internal the container builds it */
    public function __construct(private Proofs $proofs, private SecurityEvents $events, private LaravelSessions $sessions) {}

    public function handle(Verified $event): void
    {
        $deviceBound = ($event->passkey->credential['backupEligible'] ?? null) === false;

        $this->proofs->recordInsteadOfPassword($event->user, Proof::passkey(deviceBound: $deviceBound));
    }

    public function registered(PasskeyRegistered $event): void
    {
        $this->report($event->user, $event->passkey->credential, 'create');
    }

    public function deleted(PasskeyDeleted $event): void
    {
        $this->report($event->user, $event->passkey->credential, 'delete');
    }

    /** @param  array<string, mixed>  $credential */
    private function report(Authenticatable $user, array $credential, string $changeType): void
    {
        if (! $this->sessions->isGuards($user, credentialChanged: true)) {
            return;
        }

        $transports = $credential['transports'] ?? [];
        $credentialType = is_array($transports) && in_array('internal', $transports, true) ? 'fido2-platform' : 'fido2-roaming';

        $this->events->credentialChanged((string) $user->getAuthIdentifier(), $credentialType, $changeType);
    }
}
