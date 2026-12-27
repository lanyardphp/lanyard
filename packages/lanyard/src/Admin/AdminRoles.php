<?php

namespace Lanyard\Admin;

use DateInterval;
use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\ValidationException;
use Lanyard\Contracts\People;
use Lanyard\Contracts\SignInGate;
use Lanyard\Events\AdminRoleChanged;
use Lanyard\Support\UtcDateTime;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use stdClass;

/**
 * Admin roles, held just in time unless lanyard.admin.standing_roles is on.
 * An owner (or an operator, through lanyard:admin) makes someone eligible
 * for a role over everything, one group or one app. Just in time, nobody
 * holds a role standing: the eligible person activates it for a while with
 * a reason, and it ends at active_until: the first read after that ends it
 * (allows(), active(), of()), as does lanyard:sweep, and whichever comes
 * first writes the "ended" row, once. They or an owner may end it early.
 * With standing roles, a grant is active until it's revoked, and
 * activate() and breakGlass() refuse. An activation from before the switch
 * still ends at its time, as above, with one "expired" row, and the role
 * stays active.
 *
 * allows() is the one check of what an admin may do (Ability's map). The
 * rest of the governance API records who acted without checking: the
 * console asks here first. Each change dispatches AdminRoleChanged inside
 * its transaction, so the audit log's row commits with it.
 */
final readonly class AdminRoles
{
    /** How long a break-glass owner activation lasts. */
    public const int BREAK_GLASS_MINUTES = 60;

    /** A reason's longest, in characters. */
    public const int REASON_MAX_LENGTH = 500;

    private const int MAX_ACTIVATION_MINUTES = 240;

    public function __construct(
        private DatabaseManager $db,
        private Tables $tables,
        private ClockInterface $clock,
        private Repository $config,
        private Dispatcher $events,
        private People $people,
        private SignInGate $signIns,
        private LoggerInterface $log,
    ) {}

    /**
     * Make the person eligible for the role over the scope; one already
     * eligible stays as they are.
     *
     * @param  string|null  $actorId  who granted it: a person's ID, or null for an operator or the host's code
     * @return bool whether it's new
     *
     * @throws ValidationException for an owner narrowed to a group or app, an app admin narrowed to a group, or someone who may not sign in
     */
    public function grant(string $userId, Role $role, RoleScope $scope, ?string $actorId): bool
    {
        $this->checkScope($role, $scope);
        $this->checkMaySignIn($userId);

        return $this->db->transaction(function () use ($userId, $role, $scope, $actorId) {
            $added = $this->table()->insertOrIgnore([
                'user_id' => $userId,
                'role' => $role->value,
                'scope_type' => $scope->type,
                'scope_id' => $scope->id,
                'granted_by' => $actorId,
                'break_glass' => false,
                'created_at' => UtcDateTime::now($this->clock),
            ]) === 1;

            if ($added) {
                $this->changed(AdminRoleChanged::GRANTED, $userId, $role, $scope, $actorId);
            }

            return $added;
        });
    }

    /**
     * The person is no longer eligible, and an activation of it ends with it.
     *
     * @param  string|null  $actorId  who revoked it: a person's ID, or null for an operator or the host's code
     * @return bool whether they were eligible
     */
    public function revoke(string $userId, Role $role, RoleScope $scope, ?string $actorId): bool
    {
        return $this->db->transaction(function () use ($userId, $role, $scope, $actorId) {
            $row = $this->eligibility($userId, $role, $scope);
            $row = $row === null ? null : $this->current($row);
            $revoked = $row !== null && $this->table()->where('id', $row->id)->delete() === 1;

            if ($revoked) {
                $this->changed(AdminRoleChanged::REVOKED, $userId, $role, $scope, $actorId, details: $row->active_until === null ? [] : ['active_until' => self::time((string) $row->active_until)]);
            }

            return $revoked;
        });
    }

    /**
     * Revoke everyone's role over the scope (Groups::delete()), each with its
     * row, as revoke() does.
     *
     * @param  string|null  $actorId  who removed it: a person's ID, or null for an operator or the host's code
     */
    public function revokeAllOver(RoleScope $scope, ?string $actorId): void
    {
        $this->revokeEach($this->table()->where(['scope_type' => $scope->type, 'scope_id' => $scope->id]), $actorId);
    }

    /**
     * The person takes a role they're eligible for, for $minutes (at most
     * lanyard.admin.max_activation), with a reason. One active already gets
     * the new end and reason. The console asks for a fresh verification first.
     *
     * @throws ValidationException with standing roles, without a reason, past the longest activation, for a role they aren't eligible for, or someone who may not sign in
     */
    public function activate(string $userId, Role $role, RoleScope $scope, int $minutes, string $reason): AdminRole
    {
        if ($this->standing()) {
            throw ValidationException::withMessages(['role' => 'Admin roles are standing here (lanyard.admin.standing_roles), so there is nothing to activate (role).']);
        }

        $reason = self::reason($reason);
        $longest = (int) $this->config->get('lanyard.admin.max_activation', self::MAX_ACTIVATION_MINUTES);

        if ($minutes < 1 || $minutes > $longest) {
            throw ValidationException::withMessages(['minutes' => "An activation lasts from 1 to {$longest} minutes (minutes)."]);
        }

        $this->checkMaySignIn($userId);

        return $this->db->transaction(function () use ($userId, $role, $scope, $minutes, $reason) {
            $row = $this->eligibility($userId, $role, $scope)
                ?? throw ValidationException::withMessages(['role' => 'They aren\'t eligible for that role over that (role).']);

            return $this->start(AdminRoleChanged::ACTIVATED, $this->current($row), $minutes, $reason, $userId, false);
        });
    }

    /**
     * Owner for an hour from the shell, for someone already eligible to be
     * an owner, without the console's fresh verification (shell access is the
     * admin role already). Writes its own row, and alerts the log.
     *
     * @throws ValidationException with standing roles, without a reason, for someone not eligible to be an owner, or someone who may not sign in
     */
    public function breakGlass(string $userId, string $reason): AdminRole
    {
        if ($this->standing()) {
            throw ValidationException::withMessages(['person' => 'Admin roles are standing here (lanyard.admin.standing_roles), so someone eligible to be an owner is one already (person).']);
        }

        $reason = self::reason($reason);
        $this->checkMaySignIn($userId);

        $activation = $this->db->transaction(function () use ($userId, $reason) {
            $row = $this->eligibility($userId, Role::Owner, RoleScope::everything())
                ?? throw ValidationException::withMessages(['person' => 'They aren\'t eligible to be an owner (person).']);

            return $this->start(AdminRoleChanged::BREAK_GLASS_ACTIVATED, $this->current($row), self::BREAK_GLASS_MINUTES, $reason, null, true);
        });

        $this->log->alert('Break-glass owner access for user {user_id} until {active_until}: {reason}', [
            'user_id' => $userId,
            'active_until' => self::time($activation->activeUntil ?? $this->now()),
            'reason' => $reason,
        ]);

        return $activation;
    }

    /**
     * End an activation before its time.
     *
     * @param  string|null  $actorId  who ended it: the person, an owner, or null for an operator or the host's code
     * @return bool whether this ended it (false: there was no activation to end)
     */
    public function end(string $userId, Role $role, RoleScope $scope, ?string $actorId): bool
    {
        $row = $this->eligibility($userId, $role, $scope);

        return $row !== null && $row->active_until !== null && $this->endActivation($row, $actorId);
    }

    /**
     * The person is no longer eligible for any role, and whatever they have
     * active ends with it, as revoke() does each: when they're offboarded or
     * gone.
     *
     * @param  string|null  $actorId  who revoked them: a person's ID, or null for an operator or the host's code
     * @return int how many roles they were eligible for
     */
    public function revokeAll(string $userId, ?string $actorId): int
    {
        return count(array_filter($this->of($userId), fn (AdminRole $role) => $this->revoke($userId, $role->role, $role->scope, $actorId)));
    }

    /** End every activation whose time is up (lanyard:sweep); returns how many this ended. */
    public function endExpired(): int
    {
        $rows = $this->table()->whereNotNull('active_until')->where('active_until', '<=', $this->now())->orderBy('id')->get();

        return count(array_filter($rows->all(), fn (stdClass $row) => $this->endActivation($row, null)));
    }

    /**
     * Whether the person, by a role they have active now, may do this over
     * the group or app given (null: over nothing in particular), and, given a
     * person to act on, on them: never on themselves, and only an active
     * owner on someone eligible for any admin role, active or not.
     */
    public function allows(string $userId, Ability $ability, ?RoleScope $over = null, ?string $onPerson = null): bool
    {
        $active = $this->active($userId);

        if ($onPerson !== null && ! $this->mayActOn($userId, $onPerson, $active)) {
            return false;
        }

        foreach ($active as $role) {
            if ($ability->heldBy($role->role, $role->scope, $over)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<AdminRole> the person's roles active now */
    public function active(string $userId): array
    {
        return array_values(array_filter($this->of($userId), fn (AdminRole $role) => $role->isActive()));
    }

    /** @return list<AdminRole> every role the person is eligible for, active or not, oldest grant first */
    public function of(string $userId): array
    {
        return $this->read($this->table()->where('user_id', $userId));
    }

    /** @return list<AdminRole> everyone's, by person, then oldest grant first */
    public function all(): array
    {
        return $this->read($this->table()->orderBy('user_id'));
    }

    /**
     * Activate the row for $minutes; the reason goes into the audit row too.
     *
     * @param  string|null  $actorId  the person, or null for the shell's break-glass
     */
    private function start(string $change, stdClass $row, int $minutes, string $reason, ?string $actorId, bool $breakGlass): AdminRole
    {
        $now = $this->now();
        $until = $now->add(new DateInterval("PT{$minutes}M"));
        $this->table()->where('id', $row->id)->update(['activated_at' => $now, 'active_until' => $until, 'active_reason' => $reason, 'break_glass' => $breakGlass]);
        $role = AdminRole::fromRow((object) [...(array) $row, 'activated_at' => $now->format('Y-m-d H:i:s'), 'active_until' => $until->format('Y-m-d H:i:s'), 'active_reason' => $reason, 'break_glass' => $breakGlass]);
        $details = $breakGlass ? ['active_until' => self::time($until)] : ['active_until' => self::time($until), 'minutes' => $minutes];
        $this->changed($change, $role->userId, $role->role, $role->scope, $actorId, $reason, $details);

        return $role;
    }

    /**
     * Clears the activation the row was read with, in one conditional
     * update, and writes the "ended" row in the same transaction only when
     * that update changed it: of a request, the sweep and an early end that
     * meet the same activation, one ends it. Once its time is up it ended by
     * expiry, with nobody as the actor, whoever came.
     */
    private function endActivation(stdClass $row, ?string $actorId): bool
    {
        $expired = UtcDateTime::parse((string) $row->active_until) <= $this->now();

        return $this->db->transaction(function () use ($row, $actorId, $expired) {
            $ended = $this->table()
                ->where('id', $row->id)
                ->where('active_until', $row->active_until)
                ->update(['activated_at' => null, 'active_until' => null, 'active_reason' => null, 'break_glass' => false]) === 1;

            if ($ended) {
                $scope = RoleScope::stored((string) $row->scope_type, (string) $row->scope_id);
                $this->changed(AdminRoleChanged::ENDED, (string) $row->user_id, Role::from((string) $row->role), $scope, $expired ? null : $actorId, details: [
                    'active_until' => self::time((string) $row->active_until),
                    'ended' => $expired ? 'expired' : 'early',
                ]);
            }

            return $ended;
        });
    }

    private function revokeEach(Builder $rows, ?string $actorId): void
    {
        foreach ($rows->orderBy('id')->get() as $row) {
            $this->revoke((string) $row->user_id, Role::from((string) $row->role), RoleScope::stored((string) $row->scope_type, (string) $row->scope_id), $actorId);
        }
    }

    /** The row as it is now: an activation whose time is up ended first. */
    private function current(stdClass $row): stdClass
    {
        if ($row->active_until === null || UtcDateTime::parse((string) $row->active_until) > $this->now()) {
            return $row;
        }

        $this->endActivation($row, null);

        return (object) [...(array) $row, 'activated_at' => null, 'active_until' => null, 'active_reason' => null, 'break_glass' => false];
    }

    /** @return list<AdminRole> */
    private function read(Builder $query): array
    {
        $standing = $this->standing();

        return array_values($query->orderBy('id')->get()->map(fn (stdClass $row) => AdminRole::fromRow($this->current($row), $standing))->all());
    }

    /** @param  list<AdminRole>  $active */
    private function mayActOn(string $userId, string $personId, array $active): bool
    {
        if ($personId === $userId) {
            return false;
        }

        foreach ($active as $role) {
            if ($role->role === Role::Owner) {
                return true;
            }
        }

        return ! $this->table()->where('user_id', $personId)->exists();
    }

    private function eligibility(string $userId, Role $role, RoleScope $scope): ?stdClass
    {
        $row = $this->table()->where(['user_id' => $userId, 'role' => $role->value, 'scope_type' => $scope->type, 'scope_id' => $scope->id])->first();

        return $row instanceof stdClass ? $row : null;
    }

    /** @throws ValidationException */
    private function checkScope(Role $role, RoleScope $scope): void
    {
        if ($role === Role::Owner && ! $scope->isEverything()) {
            throw ValidationException::withMessages(['scope' => 'An owner covers everything, never one group or app (scope).']);
        }

        if ($role === Role::AppAdmin && $scope->type === RoleScope::GROUP) {
            throw ValidationException::withMessages(['scope' => 'An app admin covers every app or one, never a group (scope).']);
        }
    }

    /** @throws ValidationException for someone the host doesn't know or no longer lets sign in */
    private function checkMaySignIn(string $userId): void
    {
        $person = $this->people->find($userId);

        if ($person === null || ! $this->signIns->allowsSignIn($person)) {
            throw ValidationException::withMessages(['person' => 'They may not sign in here, so they can\'t hold an admin role (person).']);
        }
    }

    /**
     * An admin's reason, as given with a change: trimmed, required, one line
     * of at most REASON_MAX_LENGTH characters. Offboarding asks the same.
     *
     * @throws ValidationException
     */
    public static function reason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason (reason).']);
        }

        if (preg_match('/\A\P{Cc}*\z/u', $reason) !== 1) {
            throw ValidationException::withMessages(['reason' => 'A reason (reason) is text without control characters, such as a line break.']);
        }

        if (mb_strlen($reason) > self::REASON_MAX_LENGTH) {
            throw ValidationException::withMessages(['reason' => 'A reason (reason) is at most '.self::REASON_MAX_LENGTH.' characters.']);
        }

        return $reason;
    }

    /** @param  array<string, string|int|null>  $details */
    private function changed(string $change, string $userId, Role $role, RoleScope $scope, ?string $actorId, ?string $reason = null, array $details = []): void
    {
        $this->events->dispatch(new AdminRoleChanged($change, $userId, $role->value, $scope->clientId(), $scope->groupId(), $actorId, $reason, $details));
    }

    private function now(): DateTimeImmutable
    {
        return UtcDateTime::now($this->clock);
    }

    private function standing(): bool
    {
        return (bool) $this->config->get('lanyard.admin.standing_roles', false);
    }

    /** A time as the audit row gives it: ISO 8601 in UTC, to the second. */
    private static function time(DateTimeImmutable|string $at): string
    {
        return ($at instanceof DateTimeImmutable ? $at : UtcDateTime::parse($at))->format('Y-m-d\TH:i:s\Z');
    }

    private function table(): Builder
    {
        return $this->db->table($this->tables->name('admin_roles'));
    }
}
