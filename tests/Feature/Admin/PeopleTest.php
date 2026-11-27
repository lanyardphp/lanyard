<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Keyring\Activity\SecurityLog;
use Keyring\Enums\Assurance;
use Keyring\Sessions\Sessions;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Lanyard\Directory\Invitations;
use Tests\Feature\Oidc\OidcTestCase;

/**
 * The console's people: the list, found by a part of a name or an email
 * address, and a person's page, which every active role reads (their own
 * and an owner's too). An access admin over everything, or an owner,
 * invites an address: the link is shown once, and the audit log records
 * the invitation, never the address.
 */
class PeopleTest extends OidcTestCase
{
    private const string TABLE = 'lanyard_audit_events';

    private User $owner;

    private User $dana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:00:00'));
        $this->owner = $this->activeAdmin(Role::Owner, RoleScope::everything(), ['name' => 'Sam Okafor', 'email' => 'sam@example.com']);
        $this->dana = User::factory()->withSecondFactor()->create(['name' => 'Dana Reyes', 'email' => 'dana@example.com']);
    }

    public function test_the_list_is_by_name_with_each_persons_groups_and_sign_in_methods(): void
    {
        $groups = app(Groups::class);
        $groups->create('staff', 'Staff', null);
        $groups->create('ops', 'Operations', null);
        $members = app(Members::class);
        $members->add('staff', 'dana@example.com', null, null);
        $members->add('ops', 'dana@example.com', now()->addMinute(), null);
        $alex = User::factory()->create(['name' => 'Alex Kim', 'email' => 'alex@example.com']);
        $this->travel(2)->minutes();

        $this->console()->get(route('admin.people'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/people')
                ->where('search', '')
                ->where('more', false)
                ->where('canInvite', true)
                ->where('people', [
                    ['id' => (string) $alex->id, 'name' => 'Alex Kim', 'email' => 'alex@example.com', 'groups' => [], 'factors' => []],
                    ['id' => (string) $this->user->id, 'name' => 'Alice Example', 'email' => 'alice@example.test', 'groups' => [], 'factors' => ['totp']],
                    ['id' => (string) $this->dana->id, 'name' => 'Dana Reyes', 'email' => 'dana@example.com', 'groups' => ['Staff'], 'factors' => ['totp']],
                    ['id' => (string) $this->owner->id, 'name' => 'Sam Okafor', 'email' => 'sam@example.com', 'groups' => [], 'factors' => ['totp']],
                ]));
    }

    public function test_search_finds_people_by_a_part_of_their_name_or_email_whatever_its_case(): void
    {
        $found = fn (string $search) => array_column($this->console()->get(route('admin.people', ['q' => $search]))->inertiaProps('people'), 'name');

        $this->assertSame(['Dana Reyes'], $found('REY'));
        $this->assertSame(['Sam Okafor'], $found(' sam@ '));
        $this->assertSame(['Dana Reyes', 'Sam Okafor'], $found('example.com'));
        $this->assertSame([], $found('nobody'));
        $this->console()->get(route('admin.people', ['q' => 'REY']))->assertInertia(fn (Assert $page) => $page->where('search', 'REY'));
        $this->console()->get(route('admin.people', ['q' => ['x']]))->assertOk()->assertInertia(fn (Assert $page) => $page->where('search', ''));
    }

    public function test_the_list_shows_the_first_hundred_and_says_there_are_more(): void
    {
        User::factory()->count(99)->create();

        $props = $this->console()->get(route('admin.people'))->inertiaProps();

        $this->assertCount(100, $props['people']);
        $this->assertTrue($props['more']);
    }

    public function test_a_persons_page_shows_their_groups_apps_sign_ins_sessions_sign_in_methods_and_keyring_log(): void
    {
        app(Groups::class)->create('staff', 'Staff', null);
        app(Groups::class)->create('ops', 'Operations', null);
        app(Members::class)->add('staff', 'dana@example.com', '2026-12-31 23:59:59', null);
        app(Members::class)->add('ops', 'dana@example.com', now()->addMinute(), null);
        $payroll = $this->makeClient('Payroll', 'https://payroll.test', access: ClientAccess::Assigned);
        $billing = $this->makeClient('Billing', 'https://billing.test', access: ClientAccess::Assigned);
        app(Assignments::class)->assignPerson($payroll, 'dana@example.com', null, null);
        app(Assignments::class)->assignPerson($billing, 'dana@example.com', now()->addMinute(), null);
        DB::table('lanyard_grants')->insert([
            'user_id' => (string) $this->dana->id,
            'client_id' => $payroll->id,
            'sub' => 'dana-at-payroll',
            'scopes' => '["openid"]',
            'created_at' => '2026-11-20 09:00:00',
            'updated_at' => '2026-11-27 09:30:00',
        ]);
        $request = Request::create('/', server: ['REMOTE_ADDR' => '203.0.113.9']);
        $request->setLaravelSession(new Store('elsewhere', new ArraySessionHandler(120)));
        app(Sessions::class)->start($request, $this->dana, null, Assurance::AAL2);
        app(SecurityLog::class)->record('password_changed', $this->dana);
        // The Operations membership and the Billing assignment have ended.
        $this->travel(2)->minutes();

        $props = $this->console()->get(route('admin.people.show', $this->dana->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/people/show')
                ->where('person', ['id' => (string) $this->dana->id, 'name' => 'Dana Reyes', 'email' => 'dana@example.com', 'verified' => true, 'joinedAt' => '2026-11-27T10:00:00+00:00', 'disabledAt' => null])
                ->where('groups', [['name' => 'Staff', 'until' => '2026-12-31T23:59:59+00:00']])
                ->where('assignments', [['app' => 'Payroll', 'appId' => $payroll->id, 'until' => null]])
                ->where('grants', [['app' => 'Payroll', 'appId' => $payroll->id, 'firstSignedInAt' => '2026-11-20T09:00:00+00:00', 'lastSignedInAt' => '2026-11-27T09:30:00+00:00']]))
            ->inertiaProps();

        $this->assertSame([['203.0.113.9', '2026-11-27T10:00:00+00:00', false]], array_map(fn (array $session) => [$session['ip'], $session['signedInAt'], $session['current']], $props['sessions']));
        $this->assertSame([['totp', null]], array_map(fn (array $factor) => [$factor['factor'], $factor['lastUsedAt']], $props['factors']));
        $this->assertSame(['password_changed'], array_column($props['log'], 'type'));
    }

    public function test_someone_who_isnt_there_has_no_page(): void
    {
        $this->console()->get(route('admin.people.show', 999))->assertNotFound();
        $this->console()->get(route('admin.people.show', 'dana'))->assertNotFound();
    }

    public function test_every_active_role_reads_any_persons_page_their_own_and_an_owners_included(): void
    {
        $staff = app(Groups::class)->create('staff', 'Staff', null);

        foreach ([Role::AccessAdmin, Role::AppAdmin] as $role) {
            $this->flushSession();
            $admin = $this->activeAdmin($role, $role === Role::AccessAdmin ? RoleScope::group($staff->id) : RoleScope::client('some-app'));

            foreach ([$admin, $this->owner, $this->dana] as $person) {
                $this->actingAs($admin)->withAssurance(Assurance::AAL2)->get(route('admin.people.show', $person->id))->assertOk();
            }
        }

        $this->flushSession();
        $this->console()->get(route('admin.people.show', $this->owner->id))->assertOk();
    }

    public function test_inviting_shows_the_link_once_and_the_audit_log_records_the_invitation_not_the_address(): void
    {
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::everything());

        $response = $this->actingAs($admin)->withAssurance(Assurance::AAL2)->withHeaders(['X-Inertia' => 'true'])
            ->post(route('admin.people.invite'), ['email' => 'new.hire@example.com']);

        $response->assertOk()
            ->assertJsonPath('component', 'admin/people/invited')
            ->assertJsonPath('url', '/admin/people')
            ->assertJsonPath('encryptHistory', true)
            ->assertJsonPath('props.email', 'new.hire@example.com')
            ->assertJsonPath('props.days', Invitations::DAYS);
        $link = (string) $response->json('props.link');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString($link, serialize(session()->all()));
        $row = DB::table(self::TABLE)->where('action', 'person_invited')->sole();
        $this->assertSame([(string) $admin->id, null, ['invitation' => substr(hash('sha256', $link), 0, 16)]], [$row->actor_id, $row->user_id, json_decode((string) $row->details, true)]);
        $this->assertStringNotContainsString('new.hire', (string) json_encode($row));
        $this->assertSame(["Person invited · by {$admin->name}"], array_column($this->flushHeaders()->actingAs($admin)->withAssurance(Assurance::AAL2)
            ->get(route('admin.activity', ['kind' => 'access']))->inertiaProps('lines'), 'text'));

        // The link lets that address make an account, as the invite command's does.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->flushHeaders();
        $this->get($link)->assertRedirect(route('register'));
        $this->assertTrue(app(Invitations::class)->holdsInvitationFor(session()->driver(), 'New.Hire@example.com'));
    }

    public function test_only_an_access_admin_over_everything_or_an_owner_invites(): void
    {
        $staff = app(Groups::class)->create('staff', 'Staff', null);

        foreach ([[Role::AccessAdmin, RoleScope::group($staff->id)], [Role::AppAdmin, RoleScope::everything()]] as [$role, $scope]) {
            $this->flushSession();
            $admin = $this->activeAdmin($role, $scope);

            $this->actingAs($admin)->withAssurance(Assurance::AAL2)->get(route('admin.people'))
                ->assertInertia(fn (Assert $page) => $page->where('canInvite', false));
            $this->actingAs($admin)->withAssurance(Assurance::AAL2)
                ->post(route('admin.people.invite'), ['email' => 'new.hire@example.com'])
                ->assertForbidden();
        }

        $this->flushSession();
        $this->console()->post(route('admin.people.invite'), ['email' => 'new.hire@example.com'])->assertOk();
        $this->assertSame(1, DB::table(self::TABLE)->where('action', 'person_invited')->count());
    }

    public function test_an_invitation_wants_an_address_without_an_account(): void
    {
        $this->console()->post(route('admin.people.invite'), ['email' => 'not an address'])->assertSessionHasErrors('email');
        $this->console()->post(route('admin.people.invite'), ['email' => 'dana@example.com'])
            ->assertSessionHasErrors(['email' => 'dana@example.com already has an account.']);
        $this->assertSame(0, DB::table(self::TABLE)->where('action', 'person_invited')->count());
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
