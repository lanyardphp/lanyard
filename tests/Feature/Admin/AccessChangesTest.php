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
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Tests\Feature\Oidc\OidcTestCase;

/**
 * Changing who is in a group and who may use an app, from the console: a
 * member added until a day or for good and removed again on the group's
 * page, a group or a person given an app and taken off it again on the
 * app's page. An access admin over the group changes its members alone; the
 * app's access wants an access admin over the app. Nobody changes their own
 * access, and only an owner an admin's. Each change names the admin in the
 * audit log.
 */
class AccessChangesTest extends OidcTestCase
{
    private const string TABLE = 'lanyard_audit_events';

    private User $owner;

    private User $dana;

    private Group $staff;

    private Group $engineering;

    private Client $payroll;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:00:00'));
        $this->owner = $this->activeAdmin(Role::Owner, RoleScope::everything(), ['name' => 'Sam Okafor', 'email' => 'sam@example.com']);
        $this->dana = User::factory()->create(['name' => 'Dana Reyes', 'email' => 'dana@example.com']);
        $this->staff = app(Groups::class)->create('staff', 'Staff', null);
        $this->engineering = app(Groups::class)->create('engineering', 'Engineering', null);
        $this->payroll = $this->makeClient('Payroll', 'https://payroll.test', access: ClientAccess::Assigned);
    }

    public function test_adding_a_member_until_a_day_puts_them_in_the_group_and_is_in_the_audit_log_by_the_admin(): void
    {
        $this->console()->post(route('admin.members.store', $this->staff->id), ['email' => 'dana@example.com', 'until' => '2026-12-10T22:59:59.000Z'])
            ->assertRedirect(route('admin.groups.show', $this->staff->id))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Dana Reyes is in Staff.');

        $membership = GroupMember::query()->where(['group_id' => $this->staff->id, 'user_id' => (string) $this->dana->id])->sole();
        $this->assertSame('2026-12-10T22:59:59+00:00', $membership->expires_at?->toIso8601String());
        $this->assertSame((string) $this->owner->id, $membership->added_by);
        $row = DB::table(self::TABLE)->where('action', 'member_added')->sole();
        $this->assertSame([(string) $this->dana->id, (string) $this->owner->id, $this->staff->id], [$row->user_id, $row->actor_id, (int) $row->group_id]);
        $this->assertSame('Member added · Dana Reyes · Staff · by Sam Okafor', $this->console()
            ->get(route('admin.activity', ['kind' => 'access']))->inertiaProps('lines')[0]['text']);
    }

    public function test_a_member_is_added_by_an_address_someone_signs_in_with_and_an_end_still_to_come(): void
    {
        $before = DB::table(self::TABLE)->count();

        $this->console()->post(route('admin.members.store', $this->staff->id), ['email' => 'nobody@example.com'])
            ->assertSessionHasErrors(['email' => 'Nobody signs in as nobody@example.com.']);
        $this->console()->post(route('admin.members.store', $this->staff->id), ['email' => ''])
            ->assertSessionHasErrors('email');
        $this->console()->post(route('admin.members.store', $this->staff->id), ['email' => 'dana@example.com', 'until' => '2026-11-27T09:00:00Z'])
            ->assertSessionHasErrors('until');
        $this->console()->post(route('admin.members.store', 999), ['email' => 'dana@example.com'])->assertNotFound();

        $this->assertSame(0, DB::table('lanyard_group_members')->count());
        $this->assertSame($before, DB::table(self::TABLE)->count());
    }

    public function test_removing_a_member_takes_them_out_of_the_group_and_is_in_the_audit_log_by_the_admin(): void
    {
        app(Members::class)->add('staff', 'dana@example.com', null, null);

        $this->console()->delete(route('admin.members.destroy', [$this->staff->id, $this->dana->id]))
            ->assertRedirect(route('admin.groups.show', $this->staff->id))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Dana Reyes is no longer in Staff.');

        $this->assertSame(0, DB::table('lanyard_group_members')->count());
        $row = DB::table(self::TABLE)->where('action', 'member_removed')->sole();
        $this->assertSame([(string) $this->dana->id, (string) $this->owner->id, $this->staff->id], [$row->user_id, $row->actor_id, (int) $row->group_id]);

        $this->console()->delete(route('admin.members.destroy', [$this->staff->id, $this->dana->id]))->assertNotFound();
        $this->console()->delete(route('admin.members.destroy', [$this->staff->id, 999]))->assertNotFound();
    }

    public function test_a_groups_page_offers_the_member_changes_the_admin_may_make(): void
    {
        $members = app(Members::class);
        $members->add('staff', 'dana@example.com', null, null);
        $members->add('staff', 'sam@example.com', null, null);
        $members->add('engineering', 'dana@example.com', null, null);
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::group($this->staff->id), ['name' => 'Ruben Vos']);
        $members->add('staff', $admin->email, null, null);
        $as = fn () => $this->actingAs($admin)->withAssurance(Assurance::AAL2);

        $as()->get(route('admin.groups.show', $this->staff->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManageMembers', true)
                ->where('members.0.name', 'Dana Reyes')
                ->where('members.0.canRemove', true)
                ->where('members.1.name', 'Ruben Vos')
                ->where('members.1.canRemove', false)
                ->where('members.2.name', 'Sam Okafor')
                ->where('members.2.canRemove', false));
        $as()->get(route('admin.groups.show', $this->engineering->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManageMembers', false)
                ->where('members.0.canRemove', false));
    }

    public function test_an_access_admin_over_one_group_changes_its_members_and_not_another_groups(): void
    {
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::group($this->staff->id));
        $as = fn () => $this->actingAs($admin)->withAssurance(Assurance::AAL2);
        app(Members::class)->add('engineering', 'dana@example.com', null, null);

        $as()->post(route('admin.members.store', $this->engineering->id), ['email' => 'alice@example.test'])->assertForbidden();
        $as()->delete(route('admin.members.destroy', [$this->engineering->id, $this->dana->id]))->assertForbidden();
        $this->assertSame(['dana@example.com'], app(Members::class)->of('engineering')->map(fn ($member) => User::query()->find($member->user_id)?->email)->all());

        $as()->post(route('admin.members.store', $this->staff->id), ['email' => 'dana@example.com'])->assertRedirect(route('admin.groups.show', $this->staff->id));
        $as()->delete(route('admin.members.destroy', [$this->staff->id, $this->dana->id]))->assertRedirect(route('admin.groups.show', $this->staff->id));
        $this->assertSame(2, DB::table(self::TABLE)->whereIn('action', ['member_added', 'member_removed'])->where('actor_id', (string) $admin->id)->count());
    }

    public function test_nobody_changes_their_own_membership_and_only_an_owner_an_admins(): void
    {
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::everything());
        $appAdmin = User::factory()->create(['email' => 'priya@example.com']);
        app(AdminRoles::class)->grant((string) $appAdmin->id, Role::AppAdmin, RoleScope::everything(), null);
        $members = app(Members::class);
        $members->add('staff', $admin->email, null, null);
        $members->add('staff', 'priya@example.com', null, null);
        $as = fn () => $this->actingAs($admin)->withAssurance(Assurance::AAL2);
        $before = DB::table(self::TABLE)->count();

        $as()->post(route('admin.members.store', $this->engineering->id), ['email' => $admin->email])
            ->assertSessionHasErrors(['email' => 'You can’t change your own access.']);
        $as()->post(route('admin.members.store', $this->engineering->id), ['email' => 'priya@example.com'])
            ->assertSessionHasErrors(['email' => 'Only an owner changes an admin’s access.']);
        $as()->delete(route('admin.members.destroy', [$this->staff->id, $admin->id]))->assertForbidden();
        $as()->delete(route('admin.members.destroy', [$this->staff->id, $appAdmin->id]))->assertForbidden();
        $this->assertSame($before, DB::table(self::TABLE)->count());

        $this->flushSession();
        $this->console()->post(route('admin.members.store', $this->engineering->id), ['email' => 'priya@example.com'])->assertRedirect();
        $this->console()->delete(route('admin.members.destroy', [$this->staff->id, $appAdmin->id]))->assertRedirect();
        $this->assertSame(2, DB::table(self::TABLE)->whereIn('action', ['member_added', 'member_removed'])->where('actor_id', (string) $this->owner->id)->count());
    }

    public function test_giving_a_group_and_a_person_access_to_an_app_is_in_the_audit_log_by_the_admin(): void
    {
        $this->console()->post(route('admin.assignments.groups.store', $this->payroll->id), ['group' => $this->staff->id, 'until' => null])
            ->assertRedirect(route('admin.apps.show', ['client' => $this->payroll->id, 'tab' => 'access']))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Staff may use Payroll.');
        $this->console()->post(route('admin.assignments.store', $this->payroll->id), ['email' => 'dana@example.com', 'until' => '2026-12-31T12:00:00Z'])
            ->assertRedirect(route('admin.apps.show', ['client' => $this->payroll->id, 'tab' => 'access']))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Dana Reyes may use Payroll.');

        $this->console()->get(route('admin.apps.show', ['client' => $this->payroll->id, 'tab' => 'access']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('who', [
                    'groups' => [['id' => $this->staff->id, 'name' => 'Staff', 'until' => null]],
                    'people' => [['id' => (string) $this->dana->id, 'name' => 'Dana Reyes', 'until' => '2026-12-31T12:00:00+00:00', 'canRemove' => true]],
                ])
                ->where('groups', [['id' => $this->engineering->id, 'displayName' => 'Engineering'], ['id' => $this->staff->id, 'displayName' => 'Staff']]));
        $rows = DB::table(self::TABLE)->where('action', 'assigned')->orderBy('id')->get();
        $this->assertSame([[null, $this->staff->id], [(string) $this->dana->id, null]], $rows->map(fn ($row) => [$row->user_id, $row->group_id === null ? null : (int) $row->group_id])->all());
        $this->assertSame([(string) $this->owner->id], $rows->pluck('actor_id')->unique()->values()->all());
        $this->assertSame(['Assigned · Dana Reyes · Payroll · by Sam Okafor', 'Assigned · Payroll · Staff · by Sam Okafor'], array_slice(array_column($this->console()
            ->get(route('admin.activity', ['kind' => 'access']))->inertiaProps('lines'), 'text'), 0, 2));
    }

    public function test_giving_access_wants_a_group_or_someone_who_signs_in_and_an_end_still_to_come(): void
    {
        $before = DB::table(self::TABLE)->count();

        $this->console()->post(route('admin.assignments.groups.store', $this->payroll->id), ['group' => 999])->assertSessionHasErrors('group');
        $this->console()->post(route('admin.assignments.groups.store', $this->payroll->id), ['group' => $this->staff->id, 'until' => '2026-11-27T09:00:00Z'])->assertSessionHasErrors('until');
        $this->console()->post(route('admin.assignments.store', $this->payroll->id), ['email' => 'nobody@example.com'])
            ->assertSessionHasErrors(['email' => 'Nobody signs in as nobody@example.com.']);
        $this->console()->post(route('admin.assignments.store', 'no-such-app'), ['email' => 'dana@example.com'])->assertNotFound();

        $this->assertSame(0, DB::table('lanyard_client_assignments')->count());
        $this->assertSame($before, DB::table(self::TABLE)->count());
    }

    public function test_taking_a_groups_and_a_persons_access_away_is_in_the_audit_log_by_the_admin(): void
    {
        $assignments = app(Assignments::class);
        $assignments->assignGroup($this->payroll, 'staff', null, null);
        $assignments->assignPerson($this->payroll, 'dana@example.com', null, null);

        $this->console()->delete(route('admin.assignments.groups.destroy', [$this->payroll->id, $this->staff->id]))
            ->assertRedirect(route('admin.apps.show', ['client' => $this->payroll->id, 'tab' => 'access']))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Staff may no longer use Payroll.');
        $this->console()->delete(route('admin.assignments.destroy', [$this->payroll->id, $this->dana->id]))
            ->assertRedirect(route('admin.apps.show', ['client' => $this->payroll->id, 'tab' => 'access']))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Dana Reyes may no longer use Payroll.');

        $this->assertSame(0, DB::table('lanyard_client_assignments')->count());
        $this->assertSame(2, DB::table(self::TABLE)->where('action', 'unassigned')->where('actor_id', (string) $this->owner->id)->count());
        $this->console()->delete(route('admin.assignments.groups.destroy', [$this->payroll->id, $this->staff->id]))->assertNotFound();
        $this->console()->delete(route('admin.assignments.destroy', [$this->payroll->id, $this->dana->id]))->assertNotFound();
    }

    public function test_an_apps_access_wants_an_access_admin_over_the_app_not_over_the_group(): void
    {
        app(Assignments::class)->assignGroup($this->payroll, 'staff', null, null);
        $overStaff = $this->activeAdmin(Role::AccessAdmin, RoleScope::group($this->staff->id));
        $as = fn () => $this->actingAs($overStaff)->withAssurance(Assurance::AAL2);

        $as()->get(route('admin.apps.show', ['client' => $this->payroll->id, 'tab' => 'access']))
            ->assertInertia(fn (Assert $page) => $page->where('can.manageAccess', false)->where('groups', []));
        $as()->post(route('admin.assignments.groups.store', $this->payroll->id), ['group' => $this->staff->id])->assertForbidden();
        $as()->delete(route('admin.assignments.groups.destroy', [$this->payroll->id, $this->staff->id]))->assertForbidden();
        $as()->post(route('admin.assignments.store', $this->payroll->id), ['email' => 'dana@example.com'])->assertForbidden();
        $this->assertSame(1, DB::table('lanyard_client_assignments')->count());

        $this->flushSession();
        $overPayroll = $this->activeAdmin(Role::AccessAdmin, RoleScope::client($this->payroll->id));
        $this->actingAs($overPayroll)->withAssurance(Assurance::AAL2)
            ->post(route('admin.assignments.groups.store', $this->payroll->id), ['group' => $this->engineering->id])
            ->assertRedirect();
        $this->assertDatabaseHas(self::TABLE, ['action' => 'assigned', 'group_id' => $this->engineering->id, 'actor_id' => (string) $overPayroll->id]);
    }

    public function test_nobody_changes_their_own_access_to_an_app_and_only_an_owner_an_admins(): void
    {
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::everything());
        $appAdmin = User::factory()->create(['email' => 'priya@example.com']);
        app(AdminRoles::class)->grant((string) $appAdmin->id, Role::AppAdmin, RoleScope::everything(), null);
        app(Assignments::class)->assignPerson($this->payroll, 'priya@example.com', null, null);
        $as = fn () => $this->actingAs($admin)->withAssurance(Assurance::AAL2);

        $as()->post(route('admin.assignments.store', $this->payroll->id), ['email' => $admin->email])
            ->assertSessionHasErrors(['email' => 'You can’t change your own access.']);
        $as()->post(route('admin.assignments.store', $this->payroll->id), ['email' => 'priya@example.com'])
            ->assertSessionHasErrors(['email' => 'Only an owner changes an admin’s access.']);
        $as()->delete(route('admin.assignments.destroy', [$this->payroll->id, $appAdmin->id]))->assertForbidden();
        $as()->get(route('admin.apps.show', ['client' => $this->payroll->id, 'tab' => 'access']))
            ->assertInertia(fn (Assert $page) => $page->where('who.people.0.canRemove', false));

        $this->assertSame(1, DB::table('lanyard_client_assignments')->count());
    }

    public function test_a_retired_apps_access_doesnt_change(): void
    {
        app(Assignments::class)->assignGroup($this->payroll, 'staff', null, null);
        app(Clients::class)->retire($this->payroll, null);

        $this->console()->post(route('admin.assignments.groups.store', $this->payroll->id), ['group' => $this->engineering->id])->assertNotFound();
        $this->console()->post(route('admin.assignments.store', $this->payroll->id), ['email' => 'dana@example.com'])->assertNotFound();
        $this->console()->delete(route('admin.assignments.groups.destroy', [$this->payroll->id, $this->staff->id]))->assertNotFound();
        $this->assertSame(1, DB::table('lanyard_client_assignments')->count());
    }

    public function test_an_owner_named_any_way_but_their_id_keeps_their_groups_and_apps(): void
    {
        app(Members::class)->add('staff', 'sam@example.com', null, null);
        app(Assignments::class)->assignPerson($this->payroll, 'sam@example.com', null, null);
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::everything());

        foreach (["0{$this->owner->id}", "{$this->owner->id}abc"] as $person) {
            $this->actingAs($admin)->withAssurance(Assurance::AAL2)
                ->delete("/admin/groups/{$this->staff->id}/members/{$person}")
                ->assertNotFound();
            $this->actingAs($admin)->withAssurance(Assurance::AAL2)
                ->delete("/admin/apps/{$this->payroll->id}/people/{$person}")
                ->assertNotFound();
        }

        $this->assertTrue(GroupMember::query()->where('user_id', (string) $this->owner->id)->exists());
        $this->assertTrue(ClientAssignment::query()->where('user_id', (string) $this->owner->id)->whereNull('ended_at')->exists());
        $this->assertDatabaseMissing(self::TABLE, ['action' => 'member_removed']);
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
