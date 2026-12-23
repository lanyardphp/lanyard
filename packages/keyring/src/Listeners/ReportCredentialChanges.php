<?php

namespace Lanyard\Keyring\Listeners;

use Illuminate\Contracts\Auth\Authenticatable;
use Keyring\Events\AuthenticatorAdded;
use Keyring\Events\AuthenticatorRemoved;
use Keyring\Events\PasswordChanged;
use Keyring\Events\PasswordRemoved;
use Keyring\Events\PasswordReset;
use Keyring\Factors\Totp;
use Keyring\Models\Authenticator;
use Lanyard\SecurityEvents\SecurityEvents;

/**
 * Keyring's credential changes, reported to Lanyard in CAEP's words
 * (SecurityEvents::credentialChanged()), so apps with a stream are sent
 * credential-change: a password changed or reset is an update and one
 * removed a delete, an authenticator added a create and one removed a
 * delete. An authenticator app is app, a security key or passkey
 * fido2-platform when it said it's built in (the internal transport) and
 * fido2-roaming otherwise. CAEP has no type for recovery codes, email codes
 * or an app's own factor, so those report nothing: recovery codes only go
 * with a factor that does, and an email code is never a factor.
 *
 * Synchronous, after Keyring saved the change: the SET is owed before the
 * request answers. By the user's ID, which names the same person to Lanyard
 * as Keyring's guard and Lanyard's share one user provider (the adapter
 * refuses to boot otherwise).
 *
 * @internal
 */
final readonly class ReportCredentialChanges
{
    public function __construct(private SecurityEvents $events) {}

    public function passwordChanged(PasswordChanged|PasswordReset $event): void
    {
        $this->report($event->user, 'password', 'update');
    }

    public function passwordRemoved(PasswordRemoved $event): void
    {
        $this->report($event->user, 'password', 'delete');
    }

    public function authenticatorAdded(AuthenticatorAdded $event): void
    {
        $this->reportAuthenticator($event->user, $event->authenticator, 'create');
    }

    public function authenticatorRemoved(AuthenticatorRemoved $event): void
    {
        $this->reportAuthenticator($event->user, $event->authenticator, 'delete');
    }

    private function reportAuthenticator(Authenticatable $user, Authenticator $authenticator, string $changeType): void
    {
        $credentialType = match (true) {
            $authenticator->factor === Totp::KEY => 'app',
            $authenticator->credential_id !== null => in_array('internal', $authenticator->transports ?? [], true) ? 'fido2-platform' : 'fido2-roaming',
            default => null,
        };

        if ($credentialType !== null) {
            $this->report($user, $credentialType, $changeType);
        }
    }

    private function report(Authenticatable $user, string $credentialType, string $changeType): void
    {
        $this->events->credentialChanged((string) $user->getAuthIdentifier(), $credentialType, $changeType);
    }
}
