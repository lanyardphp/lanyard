<?php

namespace Lanyard\Admin;

/**
 * What an admin may do in the console, and which roles may do it: the one
 * map AdminRoles::allows() reads. An owner may do everything. Every active
 * role reads the console (its lists, the reports, the audit log). The rest
 * are an app admin's or an access admin's: over every app and group, or,
 * for those that narrow, over the one group or app their role is scoped to.
 */
enum Ability
{
    /** The console's lists, the reports and the audit log. */
    case ReadConsole;

    /** Granting and revoking admin eligibility. */
    case GrantRoles;

    case ManageSigningKeys;

    case ExportAuditLog;

    /** An app's settings, secret, streams, resources, minimum level and claim mapping. */
    case ChangeAppSettings;

    case RetryDeliveries;

    case RegisterApps;

    case RetireApps;

    /** Making an app first party (no consent asked) or third party. */
    case MakeAppFirstParty;

    /** A group's members, and when each membership ends. */
    case ManageMembers;

    case ChangeGroupMinimum;

    /** Ending the sessions of a group's members. */
    case EndSessions;

    /** An app's assignments, who may use it and whether it takes requests. */
    case ManageAppAccess;

    case DecideAccessRequests;

    /** A review of a group's members or an app's assignments. */
    case RunAccessReviews;

    /** Creating, renaming and deleting groups. */
    case ManageGroups;

    case ResetFactors;

    case UnlockAccounts;

    case InvitePeople;

    case OffboardPeople;

    /** Whether someone holding the role, over what its scope covers, has this over the given group or app (null: over nothing in particular). */
    public function heldBy(Role $role, RoleScope $scope, ?RoleScope $over = null): bool
    {
        if ($role === Role::Owner) {
            return true;
        }

        if (! in_array($role, $this->roles(), true)) {
            return false;
        }

        return $this === self::ReadConsole
            || $scope->isEverything()
            || ($this->narrows() && $over !== null && $scope->equals($over));
    }

    /** @return list<Role> the roles beside an owner's that have it */
    private function roles(): array
    {
        return match ($this) {
            self::ReadConsole => [Role::AppAdmin, Role::AccessAdmin],
            self::GrantRoles, self::ManageSigningKeys, self::ExportAuditLog => [],
            self::ChangeAppSettings, self::RetryDeliveries, self::RegisterApps, self::RetireApps, self::MakeAppFirstParty => [Role::AppAdmin],
            default => [Role::AccessAdmin],
        };
    }

    /** Whether a role scoped to one group or app has it there; otherwise only a role over everything does. */
    private function narrows(): bool
    {
        return match ($this) {
            self::ChangeAppSettings, self::RetryDeliveries,
            self::ManageMembers, self::ChangeGroupMinimum, self::EndSessions,
            self::ManageAppAccess, self::DecideAccessRequests, self::RunAccessReviews => true,
            default => false,
        };
    }
}
