<?php

namespace Lanyard\Audit;

use DateTimeInterface;

/**
 * Which audit rows to read or export (AuditLog): every condition given has
 * to hold, and none given reads everything. since is inclusive, until
 * exclusive.
 */
final readonly class AuditFilter
{
    /**
     * @param  list<string>  $actions  any of these
     * @param  list<string>|null  $clientIds  any of these clients; an empty list reads none, null any
     */
    public function __construct(
        public array $actions = [],
        public ?string $actorId = null,
        public ?string $userId = null,
        public ?string $clientId = null,
        public ?int $groupId = null,
        public ?DateTimeInterface $since = null,
        public ?DateTimeInterface $until = null,
        public ?array $clientIds = null,
    ) {}

    /**
     * The conditions given, as an export's row records them: times in
     * ISO 8601, UTC.
     *
     * @return array<string, list<string>|string|int>
     */
    public function toArray(): array
    {
        $given = array_filter([
            'actions' => $this->actions,
            'actor_id' => $this->actorId,
            'user_id' => $this->userId,
            'client_id' => $this->clientId,
            'group_id' => $this->groupId,
            'since' => $this->since === null ? null : AuditEvent::time($this->since),
            'until' => $this->until === null ? null : AuditEvent::time($this->until),
        ], fn (mixed $value) => $value !== null && $value !== []);

        return $this->clientIds === null ? $given : [...$given, 'client_ids' => $this->clientIds];
    }
}
