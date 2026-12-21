<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Keyring\Enums\Assurance;
use Keyring\Sessions\Sessions;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Tests\Feature\Oidc\OidcTestCase;

/**
 * Offboarding in the console, and letting someone sign in again. An access
 * admin over everything, or an owner, offboards a person with a reason,
 * after a verification in the last five minutes: they can't sign in, they're
 * signed out everywhere and lose every group, app, consent, admin role and
 * waiting request (Lanyard's Offboarding), each in the audit log by the
 * admin. Letting them sign in again gives none of it back. Nobody does
 * either to themselves, only an owner to an admin, and an admin narrowed to
 * a group never, even to its members.
 */
class OffboardingTest extends OidcTestCase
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
        $this->dana = User::factory()->withSecondFactor()->create(['name' => 'Dana Reyes', 'email' => 'dana@example.com']);
        $this->staff = app(Groups::class)->create('staff', 'Staff', null);
        app(Members::class)->add('staff', 'dana@example.com', null, null);
    }

    public function test_offboarding_stops_them_signing_in_signs_them_out_and_takes_their_access_in_the_audit_log(): void
    {
        $this->registerSession($this->dana);

        $this->console()->post(route('admin.people.offboard', $this->dana->id), ['reason' => 'Left the company'])
            ->assertRedirect(route('admin.people.show', $this->dana->id))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Dana Reyes is offboarded and can’t sign in.');

        $this->assertEquals(now(), $this->dana->refresh()->disabled_at);
        $this->assertCount(0, app(Sessions::class)->active($this->dana));
        $this->assertFalse(GroupMember::query()->where('user_id', (string) $this->dana->id)->exists());
        $row = DB::table(self::TABLE)->where('action', 'person_offboarded')->sole();
        $this->assertSame([(string) $this->dana->id, (string) $this->owner->id, 'Left the company'], [$row->user_id, $row->actor_id, $row->reason]);
        $this->assertDatabaseHas(self::TABLE, ['action' => 'member_removed', 'user_id' => (string) $this->dana->id, 'actor_id' => (string) $this->owner->id]);
        $this->assertSame([
            'Person offboarded · Dana Reyes · by Sam Okafor',
            'Member removed · Dana Reyes · Staff · by Sam Okafor',
        ], array_slice(array_column($this->console()->get(route('admin.activity', ['kind' => 'access']))->inertiaProps('lines'), 'text'), 0, 2));
        $this->console()->get(route('admin.people.show', $this->dana->id))->assertInertia(fn (Assert $page) => $page
            ->where('person.disabledAt', '2026-11-27T10:00:00+00:00')
            ->where('canOffboard', true));

        $this->signOutOfConsole();
        $this->post(route('login.store'), ['email' => 'dana@example.com', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_letting_them_sign_in_again_gives_no_access_back_and_is_in_the_audit_log(): void
    {
        $this->console()->post(route('admin.people.offboard', $this->dana->id), ['reason' => 'Left the company']);
        $this->travel(1)->hour();

        $this->console()->post(route('admin.people.enable', $this->dana->id))
            ->assertRedirect(route('admin.people.show', $this->dana->id))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Dana Reyes can sign in again.');

        $this->assertNull($this->dana->refresh()->disabled_at);
        $this->assertFalse(GroupMember::query()->where('user_id', (string) $this->dana->id)->exists(), 'No group comes back.');
        $this->assertDatabaseHas(self::TABLE, ['action' => 'person_enabled', 'user_id' => (string) $this->dana->id, 'actor_id' => (string) $this->owner->id]);
        $this->assertSame('Person enabled · Dana Reyes · by Sam Okafor', $this->console()
            ->get(route('admin.activity', ['kind' => 'access']))->inertiaProps('lines')[0]['text']);
        $this->console()->post(route('admin.people.enable', $this->dana->id))->assertNotFound();
        $this->assertSame(1, DB::table(self::TABLE)->where('action', 'person_enabled')->count());

        $this->signOutOfConsole();
        $this->post(route('login.store'), ['email' => 'dana@example.com', 'password' => 'password'])
            ->assertRedirect(route('keyring.login.challenge', absolute: false));
    }

    public function test_offboarding_wants_a_reason(): void
    {
        foreach (['', str_repeat('a', 501)] as $reason) {
            $this->console()->post(route('admin.people.offboard', $this->dana->id), ['reason' => $reason])->assertSessionHasErrors('reason');
        }

        $this->assertNull($this->dana->refresh()->disabled_at);
        $this->assertTrue(GroupMember::query()->where('user_id', (string) $this->dana->id)->exists());
        $this->assertDatabaseMissing(self::TABLE, ['action' => 'person_offboarded']);
        $this->console()->post(route('admin.people.offboard', 999), ['reason' => 'Left the company'])->assertNotFound();
    }

    public function test_offboarding_and_letting_them_back_want_a_verification_from_the_last_five_minutes(): void
    {
        $this->console()->freshAt(now()->subMinutes(6))
            ->post(route('admin.people.offboard', $this->dana->id), ['reason' => 'Left the company'])
            ->assertRedirect(route('keyring.confirm.challenge'));
        $this->assertNull($this->dana->refresh()->disabled_at);

        $this->console()->freshAt(now()->subMinutes(4))
            ->post(route('admin.people.offboard', $this->dana->id), ['reason' => 'Left the company'])
            ->assertRedirect(route('admin.people.show', $this->dana->id));
        $this->console()->freshAt(now()->subMinutes(6))
            ->post(route('admin.people.enable', $this->dana->id))
            ->assertRedirect(route('keyring.confirm.challenge'));
        $this->assertNotNull($this->dana->refresh()->disabled_at);
    }

    public function test_only_an_access_admin_over_everything_or_an_owner_offboards_and_never_themselves_or_another_admin_unless_an_owner(): void
    {
        $groupAdmin = $this->activeAdmin(Role::AccessAdmin, RoleScope::group($this->staff->id));
        $appAdmin = $this->activeAdmin(Role::AppAdmin, RoleScope::everything());
        $accessAdmin = $this->activeAdmin(Role::AccessAdmin, RoleScope::everything());
        $offboard = fn (User $admin, User $person) => $this->as($admin)->post(route('admin.people.offboard', $person->id), ['reason' => 'Left the company']);

        $offboard($groupAdmin, $this->dana)->assertForbidden();
        $this->as($groupAdmin)->get(route('admin.people.show', $this->dana->id))->assertInertia(fn (Assert $page) => $page->where('canOffboard', false));
        $offboard($appAdmin, $this->dana)->assertForbidden();
        $offboard($accessAdmin, $appAdmin)->assertForbidden();
        $offboard($accessAdmin, $accessAdmin)->assertForbidden();
        $offboard($this->owner, $this->owner)->assertForbidden();
        $this->assertSame(0, User::query()->whereNotNull('disabled_at')->count());

        $offboard($accessAdmin, $this->dana)->assertRedirect(route('admin.people.show', $this->dana->id));
        $this->as($groupAdmin)->post(route('admin.people.enable', $this->dana->id))->assertForbidden();
        $this->assertNotNull($this->dana->refresh()->disabled_at);

        $offboard($this->owner, $appAdmin)->assertRedirect(route('admin.people.show', $appAdmin->id));
        $this->assertSame([], app(AdminRoles::class)->of((string) $appAdmin->id), 'An offboarded admin may take no role.');
    }

    public function test_an_owner_named_any_way_but_their_id_is_not_offboarded(): void
    {
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::everything());

        foreach (["0{$this->owner->id}", "{$this->owner->id}abc"] as $person) {
            $this->as($admin)->post("/admin/people/{$person}/offboard", ['reason' => 'Left the company'])->assertNotFound();
        }

        $this->assertNull($this->owner->refresh()->disabled_at);
        $this->assertDatabaseMissing(self::TABLE, ['action' => 'person_offboarded']);
    }

    private function registerSession(User $user): void
    {
        $request = Request::create('/', server: ['REMOTE_ADDR' => '203.0.113.9']);
        $request->setLaravelSession(new Store('elsewhere', new ArraySessionHandler(120)));
        app(Sessions::class)->start($request, $user, null, Assurance::AAL2);
    }

    private function signOutOfConsole(): void
    {
        $this->flushSession();
        $this->app->make('auth')->forgetGuards();
    }

    private function console(): static
    {
        return $this->as($this->owner);
    }

    private function as(User $admin): static
    {
        $this->flushSession();

        return $this->actingAs($admin)->withAssurance(Assurance::AAL2);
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
