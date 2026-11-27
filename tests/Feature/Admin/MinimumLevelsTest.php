<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Keyring\Enums\Assurance;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\Group;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Subjects\Subjects;
use Tests\Feature\Oidc\OidcTestCase;

/**
 * Minimum levels in the console: the provider's, read only with the
 * variable that sets it, and each app's and group's. A group's is set on
 * its page by an access admin over it, and "Apply now" signs its members
 * out of every app they're signed in to, so each signs in again at it.
 * The change names the admin in the audit log.
 */
class MinimumLevelsTest extends OidcTestCase
{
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
        $this->payroll = $this->makeClient('Payroll', 'https://payroll.test');
    }

    public function test_the_page_shows_the_providers_minimum_read_only_and_each_apps_and_groups(): void
    {
        config(['lanyard.minimum_acr' => 'aal1']);
        app(Clients::class)->applySettings($this->payroll, ['min_acr' => 'aal2']);
        app(Groups::class)->setMinimumAcr('staff', 'aal2', null);
        $wiki = $this->makeClient('Wiki', 'https://wiki.test');
        app(Clients::class)->retire($this->makeClient('Old wiki', 'https://old-wiki.test'));

        $this->console()->get(route('admin.minimums'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/minimum-levels')
                ->where('provider', ['acr' => 'aal1', 'variable' => 'LANYARD_MINIMUM_ACR'])
                ->where('apps', [
                    ['id' => $this->client->id, 'name' => 'App A', 'minAcr' => null],
                    ['id' => $this->payroll->id, 'name' => 'Payroll', 'minAcr' => 'aal2'],
                    ['id' => $wiki->id, 'name' => 'Wiki', 'minAcr' => null],
                ])
                ->where('groups', [
                    ['id' => $this->engineering->id, 'displayName' => 'Engineering', 'minAcr' => null],
                    ['id' => $this->staff->id, 'displayName' => 'Staff', 'minAcr' => 'aal2'],
                ]));
    }

    public function test_raising_a_groups_minimum_with_apply_now_signs_its_members_out_of_their_apps_and_is_in_the_audit_log(): void
    {
        app(Members::class)->add('staff', 'dana@example.com', null, null);
        app(Subjects::class)->grant($this->payroll, $this->dana);

        $this->console()->patch(route('admin.groups.minimum', $this->staff->id), ['min_acr' => 'aal2', 'apply_now' => '1'])
            ->assertRedirect(route('admin.groups.show', $this->staff->id))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Saved, and its members are signed out of 1 app.');

        $this->assertSame('aal2', $this->staff->fresh()?->min_acr);
        $this->assertDatabaseHas('lanyard_security_events', ['type' => 'minimum.raised', 'user_id' => (string) $this->dana->id, 'client_id' => $this->payroll->id]);
        $row = DB::table('lanyard_audit_events')->where('action', 'group_minimum_set')->sole();
        $this->assertSame([(string) $this->owner->id, $this->staff->id], [$row->actor_id, (int) $row->group_id]);
        $this->assertSame('Group minimum set · Staff · aal2 · by Sam Okafor', $this->console()
            ->get(route('admin.activity', ['kind' => 'access']))->inertiaProps('lines')[0]['text']);
    }

    public function test_without_apply_now_the_minimum_holds_from_each_members_next_sign_in(): void
    {
        app(Members::class)->add('staff', 'dana@example.com', null, null);
        app(Subjects::class)->grant($this->payroll, $this->dana);

        $this->console()->patch(route('admin.groups.minimum', $this->staff->id), ['min_acr' => 'aal2'])
            ->assertRedirect(route('admin.groups.show', $this->staff->id))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Saved.');

        $this->assertSame('aal2', $this->staff->fresh()?->min_acr);
        $this->assertDatabaseMissing('lanyard_security_events', ['type' => 'minimum.raised']);
    }

    public function test_a_level_the_provider_doesnt_declare_is_refused_and_none_takes_it_away(): void
    {
        app(Groups::class)->setMinimumAcr('staff', 'aal2', null);
        $before = DB::table('lanyard_audit_events')->count();

        $this->console()->patch(route('admin.groups.minimum', $this->staff->id), ['min_acr' => 'aal9'])->assertSessionHasErrors('min_acr');
        $this->console()->patch(route('admin.groups.minimum', 999), ['min_acr' => 'aal2'])->assertNotFound();
        $this->assertSame('aal2', $this->staff->fresh()?->min_acr);
        $this->assertSame($before, DB::table('lanyard_audit_events')->count());

        $this->console()->patch(route('admin.groups.minimum', $this->staff->id), ['min_acr' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->staff->fresh()?->min_acr);
    }

    public function test_an_access_admin_over_one_group_sets_its_minimum_and_not_another_groups(): void
    {
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::group($this->staff->id));
        $as = fn (User $who) => $this->actingAs($who)->withAssurance(Assurance::AAL2);

        $as($admin)->patch(route('admin.groups.minimum', $this->engineering->id), ['min_acr' => 'aal2'])->assertForbidden();
        $as($admin)->patch(route('admin.groups.minimum', $this->staff->id), ['min_acr' => 'aal2'])->assertRedirect(route('admin.groups.show', $this->staff->id));
        $this->flushSession();
        $as($this->activeAdmin(Role::AppAdmin, RoleScope::everything()))->patch(route('admin.groups.minimum', $this->staff->id), ['min_acr' => null])->assertForbidden();

        $this->assertSame('aal2', $this->staff->fresh()?->min_acr);
        $this->assertNull($this->engineering->fresh()?->min_acr);
    }

    public function test_a_groups_page_offers_its_minimum_to_who_may_change_it(): void
    {
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::group($this->staff->id));
        $as = fn () => $this->actingAs($admin)->withAssurance(Assurance::AAL2);

        $as()->get(route('admin.groups.show', $this->staff->id))
            ->assertInertia(fn (Assert $page) => $page->where('canChangeMinimum', true)->where('levels', ['aal1', 'aal2', 'aal3']));
        $as()->get(route('admin.groups.show', $this->engineering->id))
            ->assertInertia(fn (Assert $page) => $page->where('canChangeMinimum', false));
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
