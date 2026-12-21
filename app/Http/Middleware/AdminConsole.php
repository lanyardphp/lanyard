<?php

namespace App\Http\Middleware;

use App\Admin\ConsoleAuthorizer;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Inertia\ResponseFactory;
use Lanyard\Access\Groups;
use Lanyard\Admin\Ability;
use Lanyard\Admin\AdminRole;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Lanyard\Clients\Clients;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin console's own gate, after the routes' second factor and recent
 * verification: someone never made an admin gets a 403, someone eligible
 * with no role active is sent to activate one (admin:eligible lets them
 * through, for that page), and the route must allow what an active role
 * holds (ConsoleAuthorizer). It shares what the admin layout shows: the nav
 * as far as their roles reach, their roles, and any break-glass owner.
 *
 * @internal
 */
final readonly class AdminConsole
{
    /** The nav, by group: each link's title, route and the ability that shows it. */
    private const array NAV = [
        'Console' => [
            ['Overview', 'admin.home', Ability::ReadConsole],
        ],
        'Directory' => [
            ['People', 'admin.people', Ability::ReadConsole],
            ['Groups', 'admin.groups', Ability::ReadConsole],
        ],
        'Apps' => [
            ['Apps', 'admin.apps', Ability::ReadConsole],
            ['Agents', 'admin.agents', Ability::ReadConsole],
        ],
        'Access' => [
            ['Requests', 'admin.requests', Ability::ReadConsole],
            ['Minimum levels', 'admin.minimums', Ability::ReadConsole],
            ['Lockouts', 'admin.lockouts', Ability::ReadConsole],
        ],
        'Activity' => [
            ['Activity', 'admin.activity', Ability::ReadConsole],
        ],
        'Settings' => [
            ['Signing keys', 'admin.keys', Ability::ReadConsole],
        ],
    ];

    public function __construct(
        private AdminRoles $roles,
        private ConsoleAuthorizer $authorizer,
        private ResponseFactory $inertia,
        private Groups $groups,
        private Clients $clients,
    ) {}

    public function handle(Request $request, Closure $next, string $needs = 'active'): Response
    {
        $adminId = (string) $request->user()?->getAuthIdentifier();
        // Reading them ends any whose time is up.
        $roles = $this->roles->of($adminId);

        abort_if($roles === [], 403);

        if ($needs !== 'eligible') {
            if (! array_filter($roles, fn (AdminRole $role) => $role->isActive())) {
                return redirect()->route('admin.activate');
            }

            $this->authorizer->authorizeRoute($request, $adminId);
        }

        $this->inertia->share([
            'adminNav' => fn () => $this->nav($adminId),
            'adminRoles' => fn () => array_map(fn (AdminRole $role) => [
                'role' => self::label($role->role),
                'scope' => $this->scope($role->scope),
                'activeUntil' => $role->activeUntil?->format(DATE_ATOM),
            ], $roles),
            'breakGlass' => fn () => $this->breakGlass(),
        ]);

        return $next($request);
    }

    /** @return list<array{title: string, items: list<array{title: string, href: string}>}> */
    private function nav(string $adminId): array
    {
        $groups = [];

        foreach (self::NAV as $title => $links) {
            $items = [];

            foreach ($links as [$label, $route, $ability]) {
                if ($this->authorizer->allows($adminId, $ability)) {
                    $items[] = ['title' => $label, 'href' => route($route, absolute: false)];
                }
            }

            if ($items !== []) {
                $groups[] = ['title' => $title, 'items' => $items];
            }
        }

        return $groups;
    }

    /** @return list<array{name: string, activeUntil: string|null}> every owner activated from the shell, while it lasts */
    private function breakGlass(): array
    {
        $activations = array_filter($this->roles->all(), fn (AdminRole $role) => $role->breakGlass && $role->isActive());
        $names = User::query()->whereKey(array_map(fn (AdminRole $role) => $role->userId, $activations))->pluck('name', 'id');

        return array_values(array_map(fn (AdminRole $role) => [
            'name' => (string) ($names[$role->userId] ?? $role->userId),
            'activeUntil' => $role->activeUntil?->format(DATE_ATOM),
        ], $activations));
    }

    /** The group's or app's name, or null for everything. */
    private function scope(RoleScope $scope): ?string
    {
        $group = $scope->groupId();
        $client = $scope->clientId();

        return match (true) {
            $group !== null => $this->groups->all()->firstWhere('id', $group)->display_name ?? "Group {$group}",
            $client !== null => $this->clients->stored($client)->name ?? $client,
            default => null,
        };
    }

    private static function label(Role $role): string
    {
        return match ($role) {
            Role::Owner => 'Owner',
            Role::AppAdmin => 'App admin',
            Role::AccessAdmin => 'Access admin',
        };
    }
}
