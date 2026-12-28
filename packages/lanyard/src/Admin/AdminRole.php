<?php

namespace Lanyard\Admin;

use DateTimeImmutable;
use Lanyard\Support\UtcDateTime;
use stdClass;

/**
 * A person's eligibility for an admin role (AdminRoles), activated until
 * activeUntil, or not (null); a standing one (lanyard.admin.standing_roles)
 * is active as long as it's granted.
 */
final readonly class AdminRole
{
    /**
     * @param  string|null  $grantedBy  who granted it: a person's ID, or null for an operator or the host's code
     * @param  bool  $breakGlass  activated from the shell (lanyard:break-glass)
     * @param  bool  $standing  held standing (lanyard.admin.standing_roles): active while granted, with nothing to activate
     */
    public function __construct(
        public int $id,
        public string $userId,
        public Role $role,
        public RoleScope $scope,
        public ?string $grantedBy,
        public ?DateTimeImmutable $activatedAt,
        public ?DateTimeImmutable $activeUntil,
        public ?string $activeReason,
        public bool $breakGlass,
        public bool $standing = false,
    ) {}

    /** @internal a row as the query builder returns it */
    public static function fromRow(stdClass $row, bool $standing = false): self
    {
        return new self(
            (int) $row->id,
            (string) $row->user_id,
            Role::from((string) $row->role),
            RoleScope::stored((string) $row->scope_type, (string) $row->scope_id),
            $row->granted_by === null ? null : (string) $row->granted_by,
            $row->activated_at === null ? null : UtcDateTime::parse((string) $row->activated_at),
            $row->active_until === null ? null : UtcDateTime::parse((string) $row->active_until),
            $row->active_reason === null ? null : (string) $row->active_reason,
            (bool) $row->break_glass,
            $standing,
        );
    }

    public function isActive(): bool
    {
        return $this->standing || $this->activeUntil !== null;
    }
}
