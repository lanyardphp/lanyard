<?php

namespace Lanyard\Audit;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Lanyard\Support\UtcDateTime;
use stdClass;

/** One row of the audit log (AuditLog), as read back. */
final readonly class AuditEvent
{
    /**
     * @param  string|null  $actorId  who did it: a person's ID, or null for an operator, the host's code or the system
     * @param  array<string, mixed>  $details  IDs, names and setting names; never a secret, a token or a person's request reason
     * @param  string|null  $reason  an admin's, given with the change
     */
    public function __construct(
        public int $id,
        public DateTimeImmutable $occurredAt,
        public ?string $actorId,
        public string $action,
        public ?string $userId,
        public ?string $clientId,
        public ?int $groupId,
        public array $details,
        public ?string $reason,
    ) {}

    /** @internal a row as the query builder returns it */
    public static function fromRow(stdClass $row): self
    {
        $details = json_decode((string) $row->details, true);

        return new self(
            (int) $row->id,
            UtcDateTime::parse((string) $row->occurred_at),
            self::nullableString($row->actor_id),
            (string) $row->action,
            self::nullableString($row->user_id),
            self::nullableString($row->client_id),
            $row->group_id === null ? null : (int) $row->group_id,
            is_array($details) ? $details : [],
            self::nullableString($row->reason),
        );
    }

    /** A time as the export writes it: ISO 8601 in UTC, to the second. */
    public static function time(DateTimeInterface $at): string
    {
        return DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * As exported, in the export's column order.
     *
     * @return array{id: int, occurred_at: string, actor_id: ?string, action: string, user_id: ?string, client_id: ?string, group_id: ?int, reason: ?string, details: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'occurred_at' => self::time($this->occurredAt),
            'actor_id' => $this->actorId,
            'action' => $this->action,
            'user_id' => $this->userId,
            'client_id' => $this->clientId,
            'group_id' => $this->groupId,
            'reason' => $this->reason,
            'details' => $this->details,
        ];
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
