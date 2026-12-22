<?php

namespace Lanyard\Access\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A change to who may use what, at what level, or what a client learns
 * about them, through the governance API (Groups, Members, Assignments,
 * AccessRequests, ClaimGroups, and Clients for a client's minimum level
 * and mapped claims), or a minimum level applied now (minimum_applied: a
 * client's or a group's with applySettings()'s $applyNow, or the
 * provider's with lanyard:apply-minimum, naming neither): dispatched once
 * the change is committed, so one rolled back says nothing. IDs and
 * strings only, never a request's reason.
 */
final readonly class AccessChanged implements ShouldDispatchAfterCommit
{
    public const string GROUP_CREATED = 'group_created';

    public const string GROUP_RENAMED = 'group_renamed';

    public const string GROUP_DELETED = 'group_deleted';

    public const string MEMBER_ADDED = 'member_added';

    public const string MEMBER_REMOVED = 'member_removed';

    public const string MEMBER_EXPIRY_SET = 'member_expiry_set';

    public const string CLIENT_ACCESS_SET = 'client_access_set';

    public const string ASSIGNED = 'assigned';

    public const string UNASSIGNED = 'unassigned';

    public const string ASSIGNMENT_EXPIRY_SET = 'assignment_expiry_set';

    public const string CLIENT_REQUESTABLE_SET = 'client_requestable_set';

    public const string REQUESTED = 'requested';

    public const string REQUEST_APPROVED = 'request_approved';

    public const string REQUEST_DENIED = 'request_denied';

    public const string CLIENT_MINIMUM_SET = 'client_minimum_set';

    public const string GROUP_MINIMUM_SET = 'group_minimum_set';

    public const string MINIMUM_APPLIED = 'minimum_applied';

    public const string CLIENT_CLAIM_MAPPED = 'client_claim_mapped';

    public const string CLAIM_GROUP_ADDED = 'claim_group_added';

    public const string CLAIM_GROUP_REMOVED = 'claim_group_removed';

    /**
     * @param  string  $change  one of the constants above
     * @param  string|null  $userId  the person it's about: the member, the person assigned, or who asked; null for a group or a client
     * @param  string|null  $actorId  who made it: a person's ID (who asked, for a request; who decided, for a decision), or null for an operator or the host's code
     * @param  array<string, string|int|null>  $details  what it was about: group_id and group (its name), client_id, display_name, access, requestable ("yes" or "no"), request_id, expires_at (ISO 8601, UTC), min_acr (null: none; for minimum_applied, the level applied), claim and path (null: no longer mapped)
     */
    public function __construct(
        public string $change,
        public ?string $userId,
        public ?string $actorId,
        public array $details,
    ) {}
}
