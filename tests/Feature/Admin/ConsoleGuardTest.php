<?php

namespace Tests\Feature\Admin;

use App\Admin\ConsoleAuthorizer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Inertia\Testing\AssertableInertia as Assert;
use Keyring\Enums\Assurance;
use Lanyard\Access\Groups;
use Lanyard\Admin\Ability;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Tests\TestCase;

/**
 * The console's guard: every /admin route wants a second factor, a recent
 * verification and an admin role active now. Someone eligible with no role
 * active is sent to activate one; anyone else gets a 403. Each route that
 * changes something names the ability it needs, checked over the group or
 * app it acts on. The tests walk the route list, so a new route can't skip
 * any of it.
 */
class ConsoleGuardTest extends TestCase
{
    use RefreshDatabase;

    /** The routes someone eligible may use with no role active. */
    private const array EXEMPT = ['admin.activate'];

    public function test_the_walk_finds_the_console(): void
    {
        $this->assertContains('admin.home', array_column($this->consoleRoutes(), 'name'));
        $this->assertContains('admin.activate', array_column($this->consoleRoutes(), 'name'));
    }

    public function test_every_console_route_asks_for_a_second_factor(): void
    {
        $owner = $this->activeAdmin(Role::Owner, RoleScope::everything());

        foreach ($this->consoleRoutes() as $route) {
            $this->actingAs($owner)->withAssurance(Assurance::AAL1)
                ->call($route['method'], $route['uri'])
                ->assertRedirect(route('keyring.confirm.challenge'));
        }
    }

    public function test_every_console_route_asks_for_a_recent_verification(): void
    {
        $owner = $this->activeAdmin(Role::Owner, RoleScope::everything());

        foreach ($this->consoleRoutes() as $route) {
            $this->actingAs($owner)->withAssurance(Assurance::AAL2)->freshAt(now()->subMinutes(16))
                ->call($route['method'], $route['uri'])
                ->assertRedirect(route('keyring.confirm.challenge'));
        }
    }

    public function test_every_console_route_refuses_someone_never_made_an_admin(): void
    {
        $person = User::factory()->withSecondFactor()->create();

        foreach ($this->consoleRoutes() as $route) {
            $this->actingAs($person)->withAssurance(Assurance::AAL2)
                ->call($route['method'], $route['uri'])
                ->assertForbidden();
        }
    }

    public function test_someone_eligible_with_no_role_active_is_sent_to_activate_one(): void
    {
        $person = User::factory()->withSecondFactor()->create();
        app(AdminRoles::class)->grant((string) $person->id, Role::AccessAdmin, RoleScope::everything(), null);

        foreach ($this->consoleRoutes() as $route) {
            $response = $this->actingAs($person)->withAssurance(Assurance::AAL2)->call($route['method'], $route['uri']);

            if (in_array($route['name'], self::EXEMPT, true)) {
                $this->assertNotContains($response->getStatusCode(), [302, 303, 403], "{$route['name']} is open to them");
            } else {
                $response->assertRedirect(route('admin.activate'));
            }
        }
    }

    public function test_the_activation_page_shows_what_they_may_activate(): void
    {
        $person = User::factory()->withSecondFactor()->create();
        app(AdminRoles::class)->grant((string) $person->id, Role::AccessAdmin, RoleScope::everything(), null);

        $this->actingAs($person)->withAssurance(Assurance::AAL2)
            ->get(route('admin.activate'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/activate')
                ->where('adminRoles', [['role' => 'Access admin', 'scope' => null, 'activeUntil' => null]])
                ->where('adminNav', []));
    }

    public function test_a_role_whose_time_is_up_sends_its_admin_to_activate_again(): void
    {
        $owner = $this->activeAdmin(Role::Owner, RoleScope::everything(), minutes: 15);

        $this->actingAs($owner)->withAssurance(Assurance::AAL2)->get(route('admin.home'))->assertOk();

        $this->travel(15)->minutes();

        $this->actingAs($owner)->withAssurance(Assurance::AAL2)
            ->get(route('admin.home'))
            ->assertRedirect(route('admin.activate'));
        $this->assertDatabaseCount('lanyard_audit_events', 3);
        $this->assertDatabaseHas('lanyard_audit_events', ['action' => 'admin_role_ended', 'user_id' => (string) $owner->id, 'actor_id' => null]);
    }

    public function test_the_console_shows_each_active_role_and_any_break_glass_owner(): void
    {
        $this->freezeSecond();
        $sam = User::factory()->withSecondFactor()->create(['name' => 'Sam Okafor']);
        app(AdminRoles::class)->grant((string) $sam->id, Role::Owner, RoleScope::everything(), null);
        app(AdminRoles::class)->breakGlass((string) $sam->id, 'Nobody else can sign in');
        $staff = app(Groups::class)->create('staff', 'Staff', null);
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::group($staff->id), minutes: 60);

        $this->actingAs($admin)->withAssurance(Assurance::AAL2)
            ->get(route('admin.home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/home')
                ->where('adminRoles', [['role' => 'Access admin', 'scope' => 'Staff', 'activeUntil' => now()->addHour()->utc()->format(DATE_ATOM)]])
                ->where('breakGlass', [['name' => 'Sam Okafor', 'activeUntil' => now()->addHour()->utc()->format(DATE_ATOM)]])
                ->where('adminNav', [
                    ['title' => 'Console', 'items' => [['title' => 'Overview', 'href' => '/admin']]],
                    ['title' => 'Directory', 'items' => [['title' => 'People', 'href' => '/admin/people'], ['title' => 'Groups', 'href' => '/admin/groups']]],
                    ['title' => 'Apps', 'items' => [['title' => 'Apps', 'href' => '/admin/apps'], ['title' => 'Agents', 'href' => '/admin/agents']]],
                    ['title' => 'Access', 'items' => [['title' => 'Requests', 'href' => '/admin/requests'], ['title' => 'Minimum levels', 'href' => '/admin/minimum-levels'], ['title' => 'Lockouts', 'href' => '/admin/lockouts']]],
                    ['title' => 'Activity', 'items' => [['title' => 'Activity', 'href' => '/admin/activity']]],
                    ['title' => 'Settings', 'items' => [['title' => 'Signing keys', 'href' => '/admin/keys']]],
                ]));
    }

    public function test_every_route_that_changes_something_is_in_the_ability_map(): void
    {
        $names = array_column($this->consoleRoutes(), 'name');
        $changing = array_column(array_filter(
            $this->consoleRoutes(),
            fn (array $route) => ! in_array($route['method'], ['GET', 'HEAD', 'OPTIONS'], true) && ! in_array($route['name'], self::EXEMPT, true),
        ), 'name');

        $this->assertSame([], array_values(array_diff($changing, array_keys(ConsoleAuthorizer::routes()))), 'Each needs an ability in ConsoleAuthorizer::routes()');
        $this->assertSame([], array_values(array_diff(array_keys(ConsoleAuthorizer::routes()), $names)), 'Each is a console route');
    }

    public function test_every_mapped_route_refuses_an_admin_over_another_group_or_app(): void
    {
        $someone = User::factory()->create();
        $checked = [];

        foreach ($this->consoleRoutes(['client' => 'the-app', 'group' => '1', 'person' => (string) $someone->id]) as $route) {
            $ability = ConsoleAuthorizer::routes()[$route['name']] ?? null;

            if ($ability === null) {
                continue;
            }

            $role = $ability->heldBy(Role::AppAdmin, RoleScope::everything()) ? Role::AppAdmin : Role::AccessAdmin;
            $elsewhere = $role === Role::AccessAdmin && in_array('group', $route['parameters'], true) ? RoleScope::group(2) : RoleScope::client('another-app');
            // A new admin each time: the last one's session would sign the next one out.
            $this->flushSession();

            $this->actingAs($this->activeAdmin($role, $elsewhere))->withAssurance(Assurance::AAL2)
                ->call($route['method'], $route['uri'])
                ->assertForbidden();
            $checked[] = $route['name'];
        }

        $this->assertCount(count(ConsoleAuthorizer::routes()), $checked);
    }

    public function test_a_route_acts_on_the_group_or_app_it_names(): void
    {
        $over = fn (string $uri, string $path) => ConsoleAuthorizer::over((new Route('POST', $uri, fn () => null))->bind(Request::create($path, 'POST')));

        $this->assertEquals(RoleScope::group(7), $over('admin/groups/{group}/members', '/admin/groups/7/members'));
        $this->assertEquals(RoleScope::client('app-a'), $over('admin/apps/{client}/settings', '/admin/apps/app-a/settings'));
        $this->assertNull($over('admin/apps', '/admin/apps'));
        // An app's assignment of a group is the app's access.
        $this->assertEquals(RoleScope::client('app-a'), $over('admin/apps/{client}/groups/{group}', '/admin/apps/app-a/groups/7'));
    }

    private function activeAdmin(Role $role, RoleScope $scope, int $minutes = 60): User
    {
        $admin = User::factory()->withSecondFactor()->create();
        $roles = app(AdminRoles::class);
        $roles->grant((string) $admin->id, $role, $scope, null);
        $roles->activate((string) $admin->id, $role, $scope, $minutes, 'Looking after the console');

        return $admin;
    }

    /**
     * @param  array<string, string>  $parameters  the values for the routes' parameters
     * @return list<array{name: string, method: string, uri: string, parameters: list<string>}>
     */
    private function consoleRoutes(array $parameters = []): array
    {
        $routes = array_filter(Routes::getRoutes()->getRoutes(), fn (Route $route) => $route->uri() === 'admin' || str_starts_with($route->uri(), 'admin/'));

        return array_values(array_map(fn (Route $route) => [
            'name' => (string) $route->getName(),
            'method' => $route->methods()[0],
            'uri' => '/'.preg_replace_callback('/\{(\w+)\??\}/', fn (array $match) => $parameters[$match[1]] ?? 'x', $route->uri()),
            'parameters' => $route->parameterNames(),
        ], $routes));
    }
}
