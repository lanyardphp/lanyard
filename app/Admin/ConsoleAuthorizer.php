<?php

namespace App\Admin;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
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
     * and allowed on the person it names ({person}). A route that changes
     * something and isn't here is refused; one that only reads needs an
     * active role, which reads the whole console, unless it's here too (a
     * form only some roles may send).
     *
     * @return array<string, Ability>
     */
    public static function routes(): array
    {
        return [
            'admin.apps.create' => Ability::RegisterApps,
        ];
    }

    public function __construct(private AdminRoles $roles) {}

    /** Whether the admin, by a role active now, may do this over the group or app, and on the person. */
    public function allows(string $adminId, Ability $ability, ?RoleScope $over = null, ?string $onPerson = null): bool
    {
        return $this->roles->allows($adminId, $ability, $over, $onPerson);
    }

    /** @throws AuthorizationException */
    public function authorize(string $adminId, Ability $ability, ?RoleScope $over = null, ?string $onPerson = null): void
    {
        if (! $this->allows($adminId, $ability, $over, $onPerson)) {
            throw new AuthorizationException;
        }
    }

    /** @throws AuthorizationException unless the request's route allows the admin */
    public function authorizeRoute(Request $request, string $adminId): void
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            throw new AuthorizationException;
        }

        $ability = self::routes()[(string) $route->getName()]
            ?? ($request->isMethodSafe() ? Ability::ReadConsole : throw new AuthorizationException);
        $person = $route->parameter('person');

        $this->authorize($adminId, $ability, self::over($route), is_string($person) ? $person : null);
    }

    /** The group or app a route acts on, by its {group} or {client} parameter. */
    public static function over(Route $route): ?RoleScope
    {
        $group = $route->parameter('group');
        $client = $route->parameter('client');

        return match (true) {
            is_string($group) => RoleScope::group((int) $group),
            is_string($client) => RoleScope::client($client),
            default => null,
        };
    }
}
