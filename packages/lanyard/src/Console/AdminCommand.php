<?php

namespace Lanyard\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Groups;
use Lanyard\Access\Logins;
use Lanyard\Admin\AdminRole;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Lanyard\Clients\Clients;

#[Signature('lanyard:admin
    {action : grant, revoke or list}
    {person? : Who, by what they sign in with (list: everyone when left out)}
    {role? : owner, app-admin or access-admin}
    {--group= : Narrow an access admin to this group, by its name}
    {--client= : Narrow an app admin or an access admin to this client, by its ID}')]
/** @internal */
#[Description('Grant, revoke or list who may take an admin role in the console, over everything or one group or client: they activate it there for a while, with a reason, unless roles are standing (lanyard.admin.standing_roles)')]
final class AdminCommand extends Command
{
    use ReportsRefusals;

    public function handle(AdminRoles $roles, Logins $logins, Groups $groups, Clients $clients): int
    {
        $action = $this->argument('action');

        try {
            return match ($action) {
                'grant' => $this->grant($roles, $logins, $groups, $clients),
                'revoke' => $this->revoke($roles, $logins, $groups, $clients),
                'list' => $this->showAll($roles, $logins, $groups),
                default => throw ValidationException::withMessages(['action' => "The action is grant, revoke or list, not \"{$action}\" (action)."]),
            };
        } catch (ValidationException $refusal) {
            return $this->refused($refusal, ['scope' => '--group, --client']);
        }
    }

    private function grant(AdminRoles $roles, Logins $logins, Groups $groups, Clients $clients): int
    {
        [$login, $role, $scope] = $this->given($groups, $clients);
        $over = $this->describe($scope, $groups->all()->pluck('name', 'id'));

        $this->components->info($roles->grant($logins->userIdOf($login), $role, $scope, null)
            ? "\"{$login}\" may now take {$role->value} over {$over}."
            : "\"{$login}\" could already take {$role->value} over {$over}.");

        return self::SUCCESS;
    }

    private function revoke(AdminRoles $roles, Logins $logins, Groups $groups, Clients $clients): int
    {
        [$login, $role, $scope] = $this->given($groups, $clients);
        $over = $this->describe($scope, $groups->all()->pluck('name', 'id'));

        $this->components->info($roles->revoke($logins->userIdOf($login), $role, $scope, null)
            ? "\"{$login}\" may no longer take {$role->value} over {$over}."
            : "\"{$login}\" couldn't take {$role->value} over {$over}.");

        return self::SUCCESS;
    }

    private function showAll(AdminRoles $roles, Logins $logins, Groups $groups): int
    {
        $login = $this->argument('person');
        $all = $login === null ? $roles->all() : $roles->of($logins->userIdOf($login));

        if ($all === []) {
            $this->components->info('Nobody may take an admin role.');

            return self::SUCCESS;
        }

        $groupNames = $groups->all()->pluck('name', 'id');
        $this->table(['User ID', 'Role', 'Over', 'Active until', 'Granted by'], array_map(fn (AdminRole $role) => [
            self::printable($role->userId),
            $role->role->value,
            self::printable($this->describe($role->scope, $groupNames)),
            $role->activeUntil === null ? ($role->standing ? 'standing' : '') : $role->activeUntil->format('Y-m-d\TH:i:s\Z').($role->breakGlass ? ' (break-glass)' : ''),
            $role->grantedBy === null ? 'an operator' : self::printable($role->grantedBy),
        ], $all));

        return self::SUCCESS;
    }

    /**
     * @return array{string, Role, RoleScope}
     *
     * @throws ValidationException
     */
    private function given(Groups $groups, Clients $clients): array
    {
        $login = $this->argument('person') ?? throw ValidationException::withMessages(['person' => 'Name the person, by what they sign in with (person).']);
        $roleName = (string) $this->argument('role');
        $role = Role::tryFrom($roleName) ?? throw ValidationException::withMessages(['role' => "The role is owner, app-admin or access-admin, not \"{$roleName}\" (role)."]);
        $group = $this->option('group');
        $client = $this->option('client');

        $scope = match (true) {
            $group !== null && $client !== null => throw ValidationException::withMessages(['scope' => 'Narrow it to a group or a client, not both (scope).']),
            $group !== null => RoleScope::group($groups->named($group, '--group')->id),
            $client !== null => RoleScope::client(($clients->stored($client) ?? throw ValidationException::withMessages(['scope' => "There is no client \"{$client}\" (--client)."]))->id),
            default => RoleScope::everything(),
        };

        return [$login, $role, $scope];
    }

    /** @param  Collection<int, string>  $groupNames  each group's name, by its ID */
    private function describe(RoleScope $scope, Collection $groupNames): string
    {
        return match ($scope->type) {
            RoleScope::GROUP => 'group "'.($groupNames[$scope->groupId()] ?? "#{$scope->id}").'"',
            RoleScope::CLIENT => "client \"{$scope->id}\"",
            default => 'everything',
        };
    }
}
