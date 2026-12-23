<?php

namespace Lanyard\Access;

use DateTimeImmutable;
use Lanyard\Support\UtcDateTime;
use stdClass;

/**
 * One person in an access review (AccessReviews), with their last sign in
 * when it started (at lastSignInClientId; both null for never) and the
 * decision: null while it's unanswered, and Keep, with nobody and no time,
 * once the review ended without one.
 */
final readonly class AccessReviewItem
{
    /** @param  string|null  $decidedBy  who decided: a person's ID, or null for an operator, the host's code or the deadline */
    public function __construct(
        public int $id,
        public int $reviewId,
        public string $userId,
        public ?DateTimeImmutable $lastSignInAt,
        public ?string $lastSignInClientId,
        public ?ReviewDecision $decision,
        public ?string $decidedBy,
        public ?DateTimeImmutable $decidedAt,
    ) {}

    /** @internal a row as the query builder returns it, with its review's deadline, read at $now */
    public static function fromRow(stdClass $row, DateTimeImmutable $now): self
    {
        $decision = $row->decision === null ? null : ReviewDecision::from((string) $row->decision);
        $ended = UtcDateTime::parse((string) $row->deadline) <= $now;

        return new self(
            (int) $row->id,
            (int) $row->review_id,
            (string) $row->user_id,
            $row->last_sign_in_at === null ? null : UtcDateTime::parse((string) $row->last_sign_in_at),
            $row->last_sign_in_client_id === null ? null : (string) $row->last_sign_in_client_id,
            $decision ?? ($ended ? ReviewDecision::Keep : null),
            $row->decided_by === null ? null : (string) $row->decided_by,
            $row->decided_at === null ? null : UtcDateTime::parse((string) $row->decided_at),
        );
    }
}
