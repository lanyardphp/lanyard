<?php

namespace Lanyard\Laravel\Hooks;

use Illuminate\Contracts\Auth\Authenticatable;
use Lanyard\Laravel\LaravelSessions;
use Lanyard\Laravel\Proof;
use Lanyard\Laravel\Proofs;
use Lanyard\SecurityEvents\SecurityEvents;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Fortify;

/**
 * laravel/fortify's two-factor sign in: the password on one request, then
 * the code on its challenge in a later one, as late as the person likes.
 * Fortify (1.43) fires TwoFactorAuthenticationChallenged once the password
 * checks out, so the sign in counts the password from then, and
 * ValidTwoFactorAuthenticationCodeProvided once the code or a recovery code
 * is accepted, before the guard's Login, so the code (otp) is held for that
 * sign in. Keyring counts a recovery code as a code too.
 *
 * And Fortify's credential changes, as CAEP credential-change to apps with
 * a stream: its password update (a password update), two-factor turned on
 * (an app created) once the code works, so on its confirmation when
 * Fortify asks for one and on enabling only when it doesn't, and two-factor
 * turned off (an app deleted).
 *
 * Each only for the guard's people (LaravelSessions::isGuards(), which
 * Proofs asks too): Fortify on a guard of its own is about another table,
 * whose IDs may be the guard's people's too.
 *
 * @internal
 */
final readonly class FortifyTwoFactor
{
    public const string EVENT = ValidTwoFactorAuthenticationCodeProvided::class;

    public const string PASSWORD_CHECKED = TwoFactorAuthenticationChallenged::class;

    public const string PASSWORD_UPDATED = PasswordUpdatedViaController::class;

    public const string FACTOR_ENABLED = TwoFactorAuthenticationEnabled::class;

    public const string FACTOR_CONFIRMED = TwoFactorAuthenticationConfirmed::class;

    public const string FACTOR_DISABLED = TwoFactorAuthenticationDisabled::class;

    public function __construct(private Proofs $proofs, private SecurityEvents $events, private LaravelSessions $sessions) {}

    public function handle(ValidTwoFactorAuthenticationCodeProvided $event): void
    {
        if ($event->user instanceof Authenticatable) {
            $this->proofs->record($event->user, Proof::oneTimeCode());
        }
    }

    public function passwordChecked(TwoFactorAuthenticationChallenged $event): void
    {
        if ($event->user instanceof Authenticatable) {
            $this->proofs->passwordChecked($event->user);
        }
    }

    public function passwordUpdated(PasswordUpdatedViaController $event): void
    {
        $this->report($event->user, 'password', 'update');
    }

    /** Fired before the code works, so only when Fortify won't ask to confirm it. */
    public function factorEnabled(TwoFactorAuthenticationEnabled $event): void
    {
        if (! Fortify::confirmsTwoFactorAuthentication()) {
            $this->report($event->user, 'app', 'create');
        }
    }

    public function factorConfirmed(TwoFactorAuthenticationConfirmed $event): void
    {
        if (Fortify::confirmsTwoFactorAuthentication()) {
            $this->report($event->user, 'app', 'create');
        }
    }

    public function factorDisabled(TwoFactorAuthenticationDisabled $event): void
    {
        $this->report($event->user, 'app', 'delete');
    }

    private function report(mixed $user, string $credentialType, string $changeType): void
    {
        if ($user instanceof Authenticatable && $this->sessions->isGuards($user, credentialChanged: true)) {
            $this->events->credentialChanged((string) $user->getAuthIdentifier(), $credentialType, $changeType);
        }
    }
}
