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
use Keyring\Models\FailureCount;
use Keyring\Risk\RiskLocks;
use Keyring\Sessions\RegisteredSession;
use Keyring\Sessions\Sessions;
use Lanyard\Access\Groups;
use Lanyard\Access\Models\Group;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Tests\Feature\Oidc\OidcTestCase;

/**
 * A person's sessions and lockouts in the console. An access admin ends one
 * of a person's sessions, or all of them, from the person's page; one over
 * a group, only its members'. The lockouts page lists who is refused for
 * too many failures in a row, and an access admin over everything, or an
 * owner, unlocks them: a scope can't bound whom it reaches, since a scoped
 * admin adds anyone to their group. Nobody acts on themselves, and only an
 * owner on an admin. Each is in the audit log, by the admin.
 */
class SessionsAndLockoutsTest extends OidcTestCase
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
    }

    public function test_ending_one_of_a_persons_sessions_signs_that_browser_out_and_is_in_the_audit_log(): void
    {
        $laptop = $this->registerSession($this->dana, '203.0.113.9');
        $this->registerSession($this->dana, '198.51.100.7');
        $handle = app(Sessions::class)->handle($laptop);

        $this->console()->delete(route('admin.sessions.destroy', [$this->dana->id, $handle]))
            ->assertRedirect(route('admin.people.show', $this->dana->id))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Dana Reyes is signed out of that browser.');

        $this->assertSame(['198.51.100.7'], app(Sessions::class)->active($this->dana)->pluck('ip')->all());
        $row = DB::table(self::TABLE)->where('action', 'sessions_ended')->sole();
        $this->assertSame([(string) $this->dana->id, (string) $this->owner->id, '{"sessions":"one"}'], [$row->user_id, $row->actor_id, $row->details]);
        $this->assertSame('Sessions ended · Dana Reyes · one browser · by Sam Okafor', $this->console()
            ->get(route('admin.activity', ['kind' => 'logout']))->inertiaProps('lines')[0]['text']);

        $this->console()->delete(route('admin.sessions.destroy', [$this->dana->id, $handle]))->assertNotFound();
        $this->console()->delete(route('admin.sessions.destroy', [$this->dana->id, 'x']))->assertNotFound();
        $this->console()->delete(route('admin.sessions.destroy', [999, $handle]))->assertNotFound();
        $this->assertSame(1, DB::table(self::TABLE)->where('action', 'sessions_ended')->count());
    }

    public function test_signing_a_person_out_everywhere_ends_every_session_and_is_in_the_audit_log(): void
    {
        $this->registerSession($this->dana, '203.0.113.9');
        $this->registerSession($this->dana, '198.51.100.7');

        $this->console()->delete(route('admin.sessions.destroy-all', $this->dana->id))
            ->assertRedirect(route('admin.people.show', $this->dana->id))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Dana Reyes is signed out everywhere.');

        $this->assertCount(0, app(Sessions::class)->active($this->dana));
        $this->assertDatabaseHas(self::TABLE, ['action' => 'sessions_ended', 'user_id' => (string) $this->dana->id, 'actor_id' => (string) $this->owner->id, 'details' => '{"sessions":"all"}']);
        $this->assertSame('Sessions ended · Dana Reyes · everywhere · by Sam Okafor', $this->console()
            ->get(route('admin.activity', ['kind' => 'logout']))->inertiaProps('lines')[0]['text']);
    }

    public function test_a_persons_page_offers_ending_their_sessions_to_who_may(): void
    {
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::group($this->staff->id));

        $this->console()->get(route('admin.people.show', $this->dana->id))->assertInertia(fn (Assert $page) => $page->where('canEndSessions', true));
        $this->console()->get(route('admin.people.show', $this->owner->id))->assertInertia(fn (Assert $page) => $page->where('canEndSessions', false));
        $this->flushSession();
        $this->actingAs($admin)->withAssurance(Assurance::AAL2)
            ->get(route('admin.people.show', $this->dana->id))->assertInertia(fn (Assert $page) => $page->where('canEndSessions', false));
    }

    public function test_the_lockouts_page_lists_who_is_locked_out_and_of_what(): void
    {
        $this->lock($this->dana, 'password', 'password');
        $this->travel(5)->minutes();
        $this->lock($this->dana, 'totp', (string) $this->dana->authenticators()->where('factor', 'totp')->value('id'), everywhere: true);
        $failing = User::factory()->create(['name' => 'Ruben Vos']);
        FailureCount::query()->forceCreate(['authenticatable_type' => $failing->getMorphClass(), 'authenticatable_id' => $failing->id, 'factor' => 'password', 'authenticator' => 'password', 'failures' => 3]);

        $this->console()->get(route('admin.lockouts'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/lockouts')
                ->where('people', [[
                    'id' => (string) $this->dana->id,
                    'name' => 'Dana Reyes',
                    'email' => 'dana@example.com',
                    'locks' => [
                        ['factor' => 'password', 'everywhere' => false, 'since' => '2026-11-27T10:00:00+00:00'],
                        ['factor' => 'totp', 'everywhere' => true, 'since' => '2026-11-27T10:05:00+00:00'],
                    ],
                    'canUnlock' => true,
                ]]));
    }

    public function test_unlocking_lets_them_sign_in_again_and_is_in_the_audit_log(): void
    {
        $this->lock($this->dana, 'password', 'password');
        $this->lock($this->dana, 'totp', (string) $this->dana->authenticators()->where('factor', 'totp')->value('id'), everywhere: true);
        app(RiskLocks::class)->lock($this->dana, 600);

        $this->console()->post(route('admin.people.unlock', $this->dana->id))
            ->assertRedirect(route('admin.lockouts'))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Dana Reyes can sign in again.');

        $this->assertSame(0, FailureCount::query()->where('authenticatable_id', $this->dana->id)->count());
        $this->assertFalse(app(RiskLocks::class)->locked($this->dana));
        $row = DB::table(self::TABLE)->where('action', 'account_unlocked')->sole();
        $this->assertSame([(string) $this->dana->id, (string) $this->owner->id, '{"factors":["password","totp"]}'], [$row->user_id, $row->actor_id, $row->details]);
        $this->assertSame('Account unlocked · Dana Reyes · password totp · by Sam Okafor', $this->console()
            ->get(route('admin.activity', ['kind' => 'access']))->inertiaProps('lines')[0]['text']);
        $this->console()->get(route('admin.lockouts'))->assertInertia(fn (Assert $page) => $page->where('people', []));

        $this->console()->post(route('admin.people.unlock', 999))->assertNotFound();
    }

    public function test_a_group_scoped_access_admin_adds_a_person_and_may_end_their_sessions_but_is_refused_their_unlock(): void
    {
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::group($this->staff->id));
        $as = fn () => $this->actingAs($admin)->withAssurance(Assurance::AAL2);
        $this->registerSession($this->dana, '203.0.113.9');
        $this->lock($this->dana, 'password', 'password');

        $as()->delete(route('admin.sessions.destroy-all', $this->dana->id))->assertForbidden();
        $as()->post(route('admin.members.store', $this->staff->id), ['email' => 'dana@example.com'])->assertRedirect(route('admin.groups.show', $this->staff->id));
        $as()->post(route('admin.people.unlock', $this->dana->id))->assertForbidden();
        $as()->get(route('admin.lockouts'))->assertInertia(fn (Assert $page) => $page->where('people.0.canUnlock', false));
        $as()->delete(route('admin.sessions.destroy-all', $this->dana->id))->assertRedirect(route('admin.people.show', $this->dana->id));

        $this->assertCount(0, app(Sessions::class)->active($this->dana));
        $this->assertSame(1, FailureCount::query()->where('authenticatable_id', $this->dana->id)->count());
        $this->assertDatabaseMissing(self::TABLE, ['action' => 'account_unlocked']);
    }

    public function test_an_access_admin_is_refused_acting_on_an_app_admin(): void
    {
        $ruben = User::factory()->withSecondFactor()->create(['name' => 'Ruben Vos']);
        app(AdminRoles::class)->grant((string) $ruben->id, Role::AppAdmin, RoleScope::everything(), null);
        $this->registerSession($ruben, '203.0.113.9');
        $this->lock($ruben, 'password', 'password');
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::everything());
        $as = fn () => $this->actingAs($admin)->withAssurance(Assurance::AAL2);

        $as()->post(route('admin.people.unlock', $ruben->id))->assertForbidden();
        $as()->delete(route('admin.sessions.destroy-all', $ruben->id))->assertForbidden();
        $this->assertCount(1, app(Sessions::class)->active($ruben));
        $this->assertSame(1, FailureCount::query()->where('authenticatable_id', $ruben->id)->count());

        $this->flushSession();
        $this->console()->post(route('admin.people.unlock', $ruben->id))->assertRedirect(route('admin.lockouts'));
        $this->assertSame(0, FailureCount::query()->where('authenticatable_id', $ruben->id)->count());
    }

    public function test_nobody_ends_their_own_sessions_or_unlocks_themselves(): void
    {
        $this->console()->delete(route('admin.sessions.destroy-all', $this->owner->id))->assertForbidden();
        $this->console()->post(route('admin.people.unlock', $this->owner->id))->assertForbidden();
        $this->assertDatabaseMissing(self::TABLE, ['action' => 'sessions_ended']);
    }

    public function test_an_owner_or_oneself_named_any_way_but_the_id_keeps_their_sessions_and_locks(): void
    {
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::everything());
        $handle = app(Sessions::class)->handle($this->registerSession($this->owner, '203.0.113.9'));
        $this->lock($this->owner, 'password', 'password');
        $this->lock($admin, 'password', 'password');

        foreach (["0{$this->owner->id}", "{$this->owner->id}abc"] as $person) {
            $this->actingAs($admin)->withAssurance(Assurance::AAL2)->delete("/admin/people/{$person}/sessions/{$handle}")->assertNotFound();
            $this->actingAs($admin)->withAssurance(Assurance::AAL2)->delete("/admin/people/{$person}/sessions")->assertNotFound();
            $this->actingAs($admin)->withAssurance(Assurance::AAL2)->post("/admin/people/{$person}/unlock")->assertNotFound();
        }
        $this->actingAs($admin)->withAssurance(Assurance::AAL2)->post("/admin/people/0{$admin->id}/unlock")->assertNotFound();

        $this->assertCount(1, app(Sessions::class)->active($this->owner));
        $this->assertSame(2, FailureCount::query()->whereNotNull('locked_at')->count());
        $this->assertDatabaseMissing(self::TABLE, ['action' => 'sessions_ended']);
    }

    private function registerSession(User $user, string $ip): RegisteredSession
    {
        $request = Request::create('/', server: ['REMOTE_ADDR' => $ip]);
        $request->setLaravelSession(new Store('elsewhere', new ArraySessionHandler(120)));

        return app(Sessions::class)->start($request, $user, null, Assurance::AAL2);
    }

    /** As Keyring marks an authenticator refused at its cap: for browsers the account hasn't signed in from, or everywhere. */
    private function lock(User $user, string $factor, string $authenticator, bool $everywhere = false): void
    {
        FailureCount::query()->forceCreate([
            'authenticatable_type' => $user->getMorphClass(),
            'authenticatable_id' => $user->id,
            'factor' => $factor,
            'authenticator' => $authenticator,
            'failures' => 80,
            'known_failures' => $everywhere ? 20 : 0,
            'locked_at' => now(),
            'known_locked_at' => $everywhere ? now() : null,
        ]);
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
