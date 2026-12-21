<?php

namespace App\Admin;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Live;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Admin\Ability;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\RoleScope;

/**
 * Who may do what in the admin console: the one place the console asks
 * Lanyard's AdminRoles::allows(). The console's middleware checks each
 * request's route against routes(); a controller that acts on more than its
 * route names asks authorize() itself.
 *
 * @internal
 */
final readonly class ConsoleAuthorizer
{
    /**
     * The ability each console route that changes something needs, by route
     * name, held over the group or app the route names ({group}, {client})
     * and allowed on the person it names ({person}); one that names only a
     * person is held over every group they're in (onPerson()). A route that changes
     * something and isn't here is refused; one that only reads needs an
     * active role, which reads the whole console about anyone, unless it's
     * here too (a form only some roles may send).
     *
     * @return array<string, Ability>
     */
    public static function routes(): array
    {
        return [
            'admin.apps.create' => Ability::RegisterApps,
            'admin.apps.store' => Ability::RegisterApps,
            'admin.apps.access' => Ability::ManageAppAccess,
            'admin.apps.settings' => Ability::ChangeAppSettings,
            'admin.apps.secret' => Ability::ChangeAppSettings,
            'admin.apps.retire' => Ability::RetireApps,
            'admin.requests.approve' => Ability::DecideAccessRequests,
            'admin.requests.decline' => Ability::DecideAccessRequests,
            'admin.assignments.extend' => Ability::ManageAppAccess,
            'admin.members.extend' => Ability::ManageMembers,
            'admin.activity.export' => Ability::ExportAuditLog,
            'admin.people.invite' => Ability::InvitePeople,
            'admin.groups.store' => Ability::ManageGroups,
            'admin.groups.rename' => Ability::ManageGroups,
            'admin.groups.destroy' => Ability::ManageGroups,
            'admin.members.store' => Ability::ManageMembers,
            'admin.members.destroy' => Ability::ManageMembers,
            'admin.assignments.store' => Ability::ManageAppAccess,
            'admin.assignments.destroy' => Ability::ManageAppAccess,
            'admin.assignments.groups.store' => Ability::ManageAppAccess,
            'admin.assignments.groups.destroy' => Ability::ManageAppAccess,
            'admin.groups.minimum' => Ability::ChangeGroupMinimum,
            'admin.sessions.destroy' => Ability::EndSessions,
            'admin.sessions.destroy-all' => Ability::EndSessions,
            'admin.people.unlock' => Ability::UnlockAccounts,
            'admin.people.offboard' => Ability::OffboardPeople,
            'admin.people.enable' => Ability::OffboardPeople,
            'admin.keys.rotate' => Ability::ManageSigningKeys,
            'admin.keys.revoke' => Ability::ManageSigningKeys,
        ];
    }

    /**
     * The ability each of an app's settings (Clients::applySettings()) needs
     * over it: who may use it and whether it takes requests an access
     * admin's, whether people are asked to consent an app admin's over every
     * app, every other an app admin's over it.
     */
    public static function settingNeeds(string $setting): Ability
    {
        return match ($setting) {
            'access', 'requestable' => Ability::ManageAppAccess,
            'first_party' => Ability::MakeAppFirstParty,
            default => Ability::ChangeAppSettings,
        };
    }

    public function __construct(private AdminRoles $roles) {}

    /**
     * Whether the admin, by a role active now, may do this over the group or
     * app, and on the person, whose ID must be as stored: "012" isn't 12.
     */
    public function allows(string $adminId, Ability $ability, ?RoleScope $over = null, ?string $onPerson = null): bool
    {
        return ($onPerson === null || self::isId($onPerson)) && $this->roles->allows($adminId, $ability, $over, $onPerson);
    }

    /** @throws AuthorizationException */
    public function authorize(string $adminId, Ability $ability, ?RoleScope $over = null, ?string $onPerson = null): void
    {
        if (! $this->allows($adminId, $ability, $over, $onPerson)) {
            throw new AuthorizationException;
        }
    }

    /**
     * @param  array<string, mixed>  $settings  the settings to change, by Clients::applySettings()'s names
     *
     * @throws AuthorizationException unless the admin may change every one of them on the app
     */
    public function authorizeSettings(string $adminId, string $clientId, array $settings): void
    {
        foreach (array_keys($settings) as $setting) {
            $this->authorize($adminId, self::settingNeeds($setting), RoleScope::client($clientId));
        }
    }

    /**
     * For a person the route can't name, given in a form: nobody changes
     * their own access, and only an owner an admin's.
     *
     * @throws ValidationException under $field unless the admin may do this over the group or app on the person
     */
    public function authorizeOnPerson(string $adminId, Ability $ability, RoleScope $over, string $personId, string $field): void
    {
        if (! $this->allows($adminId, $ability, $over, $personId)) {
            throw ValidationException::withMessages([$field => $personId === $adminId ? 'You can’t change your own access.' : 'Only an owner changes an admin’s access.']);
        }
    }

    /**
     * Whether the admin may do this on the person, over everything or, for
     * what an admin narrowed to a group does to its members (ending their
     * sessions), over a group they're in now. Never on oneself, and only an
     * owner on an admin.
     */
    public function onPerson(string $adminId, Ability $ability, string $personId): bool
    {
        // One allows() per group they're in: fine for a few dozen groups.
        $groups = GroupMember::query()->where('user_id', $personId)->tap(new Live(Date::now()))->pluck('group_id');

        foreach ([null, ...$groups->map(fn (int|string $group) => RoleScope::group((int) $group))] as $over) {
            if ($this->allows($adminId, $ability, $over, $personId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A 404 when the person or group the route names isn't named by its ID
     * as stored ("012", "12abc").
     *
     * @throws AuthorizationException unless the request's route allows the admin
     */
    public function authorizeRoute(Request $request, string $adminId): void
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            throw new AuthorizationException;
        }

        // A controller casting "012" acts on person 12, whom the check below would never have seen.
        foreach (['person', 'group'] as $name) {
            $id = $route->parameter($name);
            abort_if(is_string($id) && ! self::isId($id), 404);
        }

        $ability = self::routes()[(string) $route->getName()]
            ?? ($request->isMethodSafe() ? Ability::ReadConsole : throw new AuthorizationException);
        // Reading isn't acting on the person: anyone's page, one's own too.
        $person = $ability === Ability::ReadConsole ? null : $route->parameter('person');
        $over = self::over($route);

        if ($over === null && is_string($person)) {
            $this->onPerson($adminId, $ability, $person) ?: throw new AuthorizationException;

            return;
        }

        $this->authorize($adminId, $ability, $over, is_string($person) ? $person : null);
    }

    /** Whether the string is a numeric ID as stored: what casting it to an int and back gives. */
    public static function isId(string $id): bool
    {
        return (string) (int) $id === $id;
    }

    /**
     * The group or app a route acts on, by its {client} or {group}
     * parameter. One under an app that names a group too, the app's
     * assignment of it, acts on the app's access.
     */
    public static function over(Route $route): ?RoleScope
    {
        $client = $route->parameter('client');
        $group = $route->parameter('group');

        return match (true) {
            is_string($client) => RoleScope::client($client),
            is_string($group) => RoleScope::group((int) $group),
            default => null,
        };
    }
}
