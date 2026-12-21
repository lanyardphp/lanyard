<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Keyring\Enums\Assurance;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\Group;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Lanyard\Clients\Clients;
use Tests\Feature\Oidc\OidcTestCase;

/**
 * The console's groups: the list and a group's page, which every active
 * role reads. An access admin over everything, or an owner, creates,
 * renames and deletes a group; an access admin over that group alone, or
 * an app admin, may not. Each change is in the audit log by the admin.
 */
class GroupsTest extends OidcTestCase
{
    private const string TABLE = 'lanyard_audit_events';

    private User $owner;

    private User $dana;

    private Group $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:00:00'));
        $this->owner = $this->activeAdmin(Role::Owner, RoleScope::everything(), ['name' => 'Sam Okafor', 'email' => 'sam@example.com']);
        $this->dana = User::factory()->create(['name' => 'Dana Reyes', 'email' => 'dana@example.com']);
        $this->staff = app(Groups::class)->create('staff', 'Staff', null);
    }

    public function test_the_list_is_by_display_name_with_each_groups_members_apps_and_minimum_level(): void
    {
        $groups = app(Groups::class);
        $groups->create('ops', 'Operations', null);
        $groups->create('eng', 'engineering', null);
        $groups->setMinimumAcr('staff', 'aal2', null);
        $members = app(Members::class);
        $members->add('staff', 'dana@example.com', null, null);
        $members->add('staff', 'alice@example.test', now()->addMinute(), null);
        $members->add('ops', 'dana@example.com', null, null);
        $payroll = $this->makeClient('Payroll', 'https://payroll.test', access: ClientAccess::Assigned);
        $billing = $this->makeClient('Billing', 'https://billing.test', access: ClientAccess::Assigned);
        $wiki = $this->makeClient('Wiki', 'https://wiki.test', access: ClientAccess::Assigned);
        $assignments = app(Assignments::class);
        $assignments->assignGroup($payroll, 'staff', null, null);
        $assignments->assignGroup($billing, 'staff', null, null);
        $assignments->assignGroup($wiki, 'staff', null, null);
        $assignments->assignGroup($wiki, 'ops', now()->addMinute(), null);
        app(Clients::class)->retire($billing, null);
        // Alice's Staff membership and Operations' Wiki assignment have ended.
        $this->travel(2)->minutes();

        $this->console()->get(route('admin.groups'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/groups')
                ->where('canManage', true)
                ->where('groups', [
                    ['id' => Group::query()->firstWhere('name', 'eng')?->id, 'name' => 'eng', 'displayName' => 'engineering', 'members' => 0, 'apps' => [], 'minAcr' => null],
                    ['id' => Group::query()->firstWhere('name', 'ops')?->id, 'name' => 'ops', 'displayName' => 'Operations', 'members' => 1, 'apps' => [], 'minAcr' => null],
                    ['id' => $this->staff->id, 'name' => 'staff', 'displayName' => 'Staff', 'members' => 1, 'apps' => ['Payroll', 'Wiki'], 'minAcr' => 'aal2'],
                ]));
    }

    public function test_a_groups_page_shows_its_live_members_with_their_ends_and_its_apps(): void
    {
        $members = app(Members::class);
        $members->add('staff', 'dana@example.com', '2026-12-31 23:59:59', null);
        $members->add('staff', 'sam@example.com', null, null);
        $members->add('staff', 'alice@example.test', now()->addMinute(), null);
        $payroll = $this->makeClient('Payroll', 'https://payroll.test', access: ClientAccess::Assigned);
        $wiki = $this->makeClient('Wiki', 'https://wiki.test', access: ClientAccess::Assigned);
        app(Assignments::class)->assignGroup($payroll, 'staff', '2026-12-31 23:59:59', null);
        app(Assignments::class)->assignGroup($wiki, 'staff', now()->addMinute(), null);
        $this->travel(2)->minutes();

        $this->console()->get(route('admin.groups.show', $this->staff->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/groups/show')
                ->where('group', ['id' => $this->staff->id, 'name' => 'staff', 'displayName' => 'Staff', 'minAcr' => null])
                ->where('members', [
                    ['id' => (string) $this->dana->id, 'name' => 'Dana Reyes', 'email' => 'dana@example.com', 'until' => '2026-12-31T23:59:59+00:00', 'canRemove' => true],
                    ['id' => (string) $this->owner->id, 'name' => 'Sam Okafor', 'email' => 'sam@example.com', 'until' => null, 'canRemove' => false],
                ])
                ->where('apps', [['app' => 'Payroll', 'appId' => $payroll->id, 'until' => '2026-12-31T23:59:59+00:00']])
                ->where('canManage', true));
    }

    public function test_a_group_that_isnt_there_has_no_page(): void
    {
        $this->console()->get(route('admin.groups.show', 999))->assertNotFound();
        $this->console()->get(route('admin.groups.show', 'staff'))->assertNotFound();
        $this->console()->patch(route('admin.groups.rename', 999), ['display_name' => 'Anyone'])->assertNotFound();
        $this->console()->delete(route('admin.groups.destroy', 999))->assertNotFound();
    }

    public function test_creating_a_group_opens_its_page_and_is_in_the_audit_log_by_the_admin(): void
    {
        $response = $this->console()->post(route('admin.groups.store'), ['name' => 'finance', 'display_name' => 'Finance']);

        $finance = Group::query()->where('name', 'finance')->sole();
        $response->assertRedirect(route('admin.groups.show', $finance->id));
        $this->assertSame('Finance', $finance->display_name);
        $row = DB::table(self::TABLE)->where('action', 'group_created')->where('group_id', $finance->id)->sole();
        $this->assertSame((string) $this->owner->id, $row->actor_id);
        $this->assertSame(['Group created · Finance · by Sam Okafor', 'Group created · Staff'], array_column($this->console()
            ->get(route('admin.activity', ['kind' => 'access']))->inertiaProps('lines'), 'text'));
    }

    public function test_a_new_group_wants_a_name_no_group_has_and_one_the_groups_claim_can_send(): void
    {
        $before = DB::table(self::TABLE)->count();

        $this->console()->post(route('admin.groups.store'), ['name' => 'staff', 'display_name' => 'Other staff'])
            ->assertSessionHasErrors(['name' => 'There is already a group named "staff".']);
        $this->console()->post(route('admin.groups.store'), ['name' => 'Big Team', 'display_name' => 'Big team'])
            ->assertSessionHasErrors('name');
        $this->console()->post(route('admin.groups.store'), ['name' => 'everyone', 'display_name' => 'Everyone'])
            ->assertSessionHasErrors('name');
        $this->console()->post(route('admin.groups.store'), ['name' => 'team', 'display_name' => ''])
            ->assertSessionHasErrors('display_name');

        $this->assertSame('Staff', $this->staff->refresh()->display_name);
        $this->assertSame(['staff'], Group::query()->pluck('name')->all());
        $this->assertSame($before, DB::table(self::TABLE)->count());
    }

    public function test_renaming_changes_the_display_name_alone_and_is_in_the_audit_log_by_the_admin(): void
    {
        $this->console()->patch(route('admin.groups.rename', $this->staff->id), ['display_name' => 'Everyone at Acme'])
            ->assertRedirect(route('admin.groups.show', $this->staff->id));

        $this->assertSame(['staff', 'Everyone at Acme'], [$this->staff->refresh()->name, $this->staff->display_name]);
        $row = DB::table(self::TABLE)->where('action', 'group_renamed')->sole();
        $this->assertSame([(string) $this->owner->id, $this->staff->id], [$row->actor_id, (int) $row->group_id]);

        $this->console()->patch(route('admin.groups.rename', $this->staff->id), ['display_name' => str_repeat('x', 256)])
            ->assertSessionHasErrors('display_name');
        $this->assertSame('Everyone at Acme', $this->staff->refresh()->display_name);
    }

    public function test_deleting_a_group_ends_its_memberships_and_assignments_and_is_in_the_audit_log_by_the_admin(): void
    {
        app(Members::class)->add('staff', 'dana@example.com', null, null);
        $payroll = $this->makeClient('Payroll', 'https://payroll.test', access: ClientAccess::Assigned);
        app(Assignments::class)->assignGroup($payroll, 'staff', null, null);

        $this->console()->delete(route('admin.groups.destroy', $this->staff->id))
            ->assertRedirect(route('admin.groups'));

        $this->assertNull(Group::query()->find($this->staff->id));
        $this->assertSame(0, DB::table('lanyard_group_members')->count());
        $this->assertSame(0, DB::table('lanyard_client_assignments')->count());
        $row = DB::table(self::TABLE)->where('action', 'group_deleted')->sole();
        $this->assertSame([(string) $this->owner->id, $this->staff->id], [$row->actor_id, (int) $row->group_id]);
        $this->assertSame('Group deleted · staff · by Sam Okafor', $this->console()
            ->get(route('admin.activity', ['kind' => 'access']))->inertiaProps('lines')[0]['text']);
    }

    public function test_only_an_access_admin_over_everything_or_an_owner_creates_renames_and_deletes_groups(): void
    {
        foreach ([[Role::AccessAdmin, RoleScope::group($this->staff->id)], [Role::AppAdmin, RoleScope::everything()]] as [$role, $scope]) {
            $this->flushSession();
            $admin = $this->activeAdmin($role, $scope);
            $as = fn () => $this->actingAs($admin)->withAssurance(Assurance::AAL2);

            $as()->get(route('admin.groups'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
            $as()->get(route('admin.groups.show', $this->staff->id))->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
            $as()->post(route('admin.groups.store'), ['name' => 'finance', 'display_name' => 'Finance'])->assertForbidden();
            $as()->patch(route('admin.groups.rename', $this->staff->id), ['display_name' => 'Renamed'])->assertForbidden();
            $as()->delete(route('admin.groups.destroy', $this->staff->id))->assertForbidden();
        }

        $this->assertSame(['staff', 'Staff'], [$this->staff->refresh()->name, $this->staff->display_name]);
        $this->assertSame(0, DB::table(self::TABLE)->whereIn('action', ['group_created', 'group_renamed', 'group_deleted'])->where('actor_id', '!=', (string) $this->owner->id)->count());

        $this->flushSession();
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::everything());
        $as = fn () => $this->actingAs($admin)->withAssurance(Assurance::AAL2);
        $as()->get(route('admin.groups'))->assertInertia(fn (Assert $page) => $page->where('canManage', true));
        $as()->post(route('admin.groups.store'), ['name' => 'finance', 'display_name' => 'Finance'])->assertRedirect();
        $as()->patch(route('admin.groups.rename', $this->staff->id), ['display_name' => 'Renamed'])->assertRedirect();
        $as()->delete(route('admin.groups.destroy', $this->staff->id))->assertRedirect(route('admin.groups'));
        $this->assertSame(3, DB::table(self::TABLE)->whereIn('action', ['group_created', 'group_renamed', 'group_deleted'])->where('actor_id', (string) $admin->id)->count());
    }

    private function console(): static
    {
        return $this->actingAs($this->owner)->withAssurance(Assurance::AAL2);
    }

    /** @param  array<string, string>  $attributes */
    private function activeAdmin(Role $role, RoleScope $scope, array $attributes = []): User
    {
        $admin = User::factory()->withSecondFactor()->create($attributes);
        $roles = app(AdminRoles::class);
        $roles->grant((string) $admin->id, $role, $scope, null);
        $roles->activate((string) $admin->id, $role, $scope, 240, 'Looking after the console');

        return $admin;
    }
}
