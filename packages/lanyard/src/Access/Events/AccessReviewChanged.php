<?php

namespace Lanyard\Access\Events;

/**
 * An access review started, or one of its people kept or removed
 * (Lanyard\Access\AccessReviews). Dispatched inside the transaction that
 * makes the change, so the audit log's row commits with it or not at all:
 * a listener of yours that does more than write to the database implements
 * ShouldHandleEventsAfterCommit. A removal's own change is an AccessChanged
 * (member_removed or unassigned) whose details carry the review_id.
 */
final readonly class AccessReviewChanged
{
    public const string STARTED = 'review_started';

    public const string DECIDED = 'review_decided';

    /**
     * @param  string  $change  one of the constants above
     * @param  string|null  $userId  whom a decision is about; null for a start
     * @param  string|null  $actorId  who started or decided: a person's ID, or null for an operator or the host's code
     * @param  string|null  $clientId  the client whose people it reviews, or null
     * @param  int|null  $groupId  the group whose members it reviews, or null
     * @param  string|null  $reason  the reviewer's, given with a decision (a removal needs one)
     * @param  array<string, string|int|null>  $details  deadline (ISO 8601, UTC) and items (how many people) for a start; item_id and decision (keep or remove) for a decision
     */
    public function __construct(
        public string $change,
        public int $reviewId,
        public ?string $userId,
        public ?string $actorId,
        public ?string $clientId,
        public ?int $groupId,
        public ?string $reason = null,
        public array $details = [],
    ) {}
}
