<?php

namespace Lanyard\Events;

/**
 * A change to who may take an admin role, or to an activation of one
 * (Lanyard\Admin\AdminRoles). Dispatched inside the transaction that makes
 * the change, so the audit log's row commits with it or not at all, and an
 * activation's end is written once: a listener of yours that does more than
 * write to the database implements ShouldHandleEventsAfterCommit.
 */
final readonly class AdminRoleChanged
{
    public const string GRANTED = 'admin_role_granted';

    public const string REVOKED = 'admin_role_revoked';

    public const string ACTIVATED = 'admin_role_activated';

    public const string ENDED = 'admin_role_ended';

    public const string BREAK_GLASS_ACTIVATED = 'break_glass_activated';

    /**
     * @param  string  $change  one of the constants above
     * @param  string  $userId  whose role it is
     * @param  string  $role  the role (Lanyard\Admin\Role's value)
     * @param  string|null  $clientId  the client the role is scoped to, or null
     * @param  int|null  $groupId  the group the role is scoped to, or null; both null: it covers everything
     * @param  string|null  $actorId  who made the change: the person, for their own activation; whoever ended one early; null for an operator, the host's code, the shell's break-glass or an activation whose time ran out
     * @param  string|null  $reason  the reason given for an activation or a break-glass
     * @param  array<string, string|int|null>  $details  active_until (ISO 8601, UTC) and minutes for an activation; active_until and ended ("expired" or "early") for an end; active_until for a revocation that ended a running activation
     */
    public function __construct(
        public string $change,
        public string $userId,
        public string $role,
        public ?string $clientId,
        public ?int $groupId,
        public ?string $actorId,
        public ?string $reason = null,
        public array $details = [],
    ) {}
}
