<?php

namespace Lanyard\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A change the host makes about a person that the audit log records: an
 * address invited to make an account. Lanyard dispatches none of these
 * itself; the host's admin pages do (the starter kit's console), and
 * Lanyard's audit log writes one row each. Dispatched once any transaction
 * around it commits. IDs only, never an address, a secret or a token.
 */
final readonly class PersonChanged implements ShouldDispatchAfterCommit
{
    public const string INVITED = 'person_invited';

    /**
     * @param  string  $change  one of the constants above
     * @param  string|null  $userId  whom it's about; null for an address that has no account yet
     * @param  string|null  $actorId  who made the change; null for an operator or the host's code
     * @param  array<string, string|int|null>  $details  invitation (an ID of the invitation link) for an invitation
     */
    public function __construct(
        public string $change,
        public ?string $userId,
        public ?string $actorId,
        public array $details = [],
    ) {}
}
