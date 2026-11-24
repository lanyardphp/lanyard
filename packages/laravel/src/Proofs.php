<?php

namespace Lanyard\Laravel;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Session\SessionManager;
use Lanyard\Laravel\Assurance\Verification;
use Psr\Clock\ClockInterface;

/**
 * What the person proved in this browser beyond the password a sign in
 * counts: a second factor, a passkey. The host resolves it from the
 * container and calls it in the request that proved it, on Laravel's
 * clock. A proof lands only on this browser's live session of the person
 * it names, and only while that person is the guard's user, given as the
 * guard's provider loads them now (LaravelSessions::isGuards()): any other
 * user is dropped without a word, so one of another guard's provider
 * (Fortify or laravel/passkeys on a guard of their own), whose ID may be
 * one of the guard's people's too, proves nothing. Nothing a request sends
 * records one.
 */
final readonly class Proofs
{
    /** Where this request's Laravel session holds proofs for a sign in later in the request: flashed for this request alone. */
    private const string HELD = 'lanyard_laravel_held';

    /** Where the browser's Laravel session keeps when a password was checked for a sign in that comes in a later request. */
    private const string PASSWORD_CHECKED = 'lanyard_laravel_password_checked';

    public function __construct(
        private LaravelSessions $sessions,
        private SessionManager $session,
        private ClockInterface $clock,
    ) {}

    /**
     * The person proved this beside their password: a second factor at sign
     * in, or on a step-up. On this browser's session when it's theirs and
     * live, and held for their sign in later in this request either way: a
     * code asked for before Auth::login(), as Fortify does, or a host's own
     * sign in of someone signed in already, whose new session takes the
     * proof from the one it replaces. Forgotten when the request ends
     * without one. Pass the person as the guard's provider loads them now:
     * any other user (another model, connection or table; for a provider
     * that isn't Eloquent, a record that differs from what it loads) is
     * dropped without a word.
     */
    public function record(Authenticatable $user, Proof $proof): void
    {
        $this->prove($user, $proof, insteadOfPassword: false);
    }

    /**
     * The person proved this in place of their password: a passkey sign in,
     * so that sign in counts no password, or a passkey answering the
     * password confirmation, so the auth.password_confirmed_at it leaves
     * counts as none either.
     */
    public function recordInsteadOfPassword(Authenticatable $user, Proof $proof): void
    {
        $this->prove($user, $proof, insteadOfPassword: true);
    }

    /**
     * The person's password checked out, and their sign in comes in a later
     * request, after a step between (Fortify's two-factor challenge): that
     * sign in counts the password from now, not from when it comes. Kept in
     * this browser's session until its next sign in, whoever's.
     */
    public function passwordChecked(Authenticatable $user): void
    {
        if (! $this->sessions->isGuards($user)) {
            return;
        }

        $this->session->driver()->put(self::PASSWORD_CHECKED, [
            'user' => (string) $user->getAuthIdentifier(),
            'at' => $this->clock->now()->getTimestamp(),
        ]);
    }

    /**
     * What was held for this person's sign in, which is starting now, and
     * when it checked their password: when an earlier request did
     * (passwordChecked()), otherwise now, and never when something stood in
     * for the password. Nothing stays held.
     *
     * @internal Listeners\SignIns calls it on the guard's Login.
     *
     * @return array{list<Verification>, ?int}
     */
    public function takeHeldFor(Authenticatable $user): array
    {
        $session = $this->session->driver();
        $userId = (string) $user->getAuthIdentifier();
        $held = array_values(array_filter((array) $session->pull(self::HELD, []), fn (array $entry) => $entry['user'] === $userId));
        $passwordChecked = (array) $session->pull(self::PASSWORD_CHECKED, []);
        $proofs = array_map(fn (array $entry) => Verification::fromArray($entry['verification']), $held);

        if (in_array(true, array_column($held, 'instead_of_password'), true)) {
            return [$proofs, null];
        }

        $checkedEarlier = ($passwordChecked['user'] ?? null) === $userId;

        return [$proofs, $checkedEarlier ? (int) $passwordChecked['at'] : $this->clock->now()->getTimestamp()];
    }

    /**
     * Nothing for someone who isn't one of the guard's people
     * (LaravelSessions::isGuards()): another table's user with the same ID
     * is someone else. What stands in for a password stands in for a
     * confirmation in this request whoever it's for, so a passkey
     * confirmation of another guard's user never counts as this browser's
     * person's password either.
     */
    private function prove(Authenticatable $user, Proof $proof, bool $insteadOfPassword): void
    {
        $session = $this->session->driver();

        if ($insteadOfPassword) {
            $this->sessions->confirmedWithoutPassword($session);
        }

        if (! $this->sessions->isGuards($user)) {
            return;
        }

        $verification = new Verification($proof, $this->clock->now()->getTimestamp());
        $hostSession = $this->sessions->liveIn($session);

        if ($hostSession?->isOf($user) === true) {
            $this->sessions->prove($hostSession, $verification);
        }

        $session->now(self::HELD, [...(array) $session->get(self::HELD, []), [
            'user' => (string) $user->getAuthIdentifier(),
            'verification' => $verification->toArray(),
            'instead_of_password' => $insteadOfPassword,
        ]]);
    }
}
