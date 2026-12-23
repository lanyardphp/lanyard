<?php

namespace Lanyard\Access;

use DateTimeImmutable;
use Lanyard\Support\UtcDateTime;
use stdClass;

/**
 * A one-off access review (AccessReviews) of one group's members (groupId)
 * or of the people assigned to one client (clientId), open until its
 * deadline; ended once that has come, when its unanswered items are kept.
 */
final readonly class AccessReview
{
    /** @param  string|null  $startedBy  who started it: a person's ID, or null for an operator or the host's code */
    public function __construct(
        public int $id,
        public ?int $groupId,
        public ?string $clientId,
        public ?string $startedBy,
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $deadline,
        public bool $ended,
    ) {}

    /** @internal a row as the query builder returns it, read at $now */
    public static function fromRow(stdClass $row, DateTimeImmutable $now): self
    {
        $deadline = UtcDateTime::parse((string) $row->deadline);

        return new self(
            (int) $row->id,
            $row->group_id === null ? null : (int) $row->group_id,
            $row->client_id === null ? null : (string) $row->client_id,
            $row->started_by === null ? null : (string) $row->started_by,
            UtcDateTime::parse((string) $row->started_at),
            $deadline,
            $deadline <= $now,
        );
    }
}
