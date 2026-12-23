<?php

namespace Lanyard\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A change about a person that the audit log records: an address invited
 * to make an account, a person's sessions ended, their account unlocked,
 * their sign-in methods reset, or the person enabled again after
 * offboarding. The host's admin pages dispatch these (the server's
 * console); Lanyard dispatches one itself, person offboarded
 * (Lanyard\People\Offboarding). The audit log writes one row each.
 * Dispatched once any transaction around it commits. IDs only, never an
 * address, a secret or a token.
 */
final readonly class PersonChanged implements ShouldDispatchAfterCommit
{
    public const string INVITED = 'person_invited';

    public const string SESSIONS_ENDED = 'sessions_ended';

    public const string UNLOCKED = 'account_unlocked';

    public const string OFFBOARDED = 'person_offboarded';

    public const string ENABLED = 'person_enabled';

    public const string FACTORS_RESET = 'factors_reset';

    /**
     * @param  string  $change  one of the constants above
     * @param  string|null  $userId  whom it's about; null for an address that has no account yet
     * @param  string|null  $actorId  who made the change; null for an operator or the host's code
     * @param  array<string, string|int|list<string>|null>  $details  invitation (an ID of the invitation link) for an invitation; sessions ("one" or "all") for sessions ended; factors (the kinds unlocked) for an unlock, or the kinds removed for a factors reset
     * @param  string|null  $reason  the admin's, given with the change (offboarding and a factors reset ask for one)
     */
    public function __construct(
        public string $change,
        public ?string $userId,
        public ?string $actorId,
        public array $details = [],
        public ?string $reason = null,
    ) {}
}
