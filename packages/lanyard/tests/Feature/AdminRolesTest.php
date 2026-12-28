<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Groups;
use Lanyard\Admin\Ability;
use Lanyard\Admin\AdminRole;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Lanyard\Clients\Clients;
use Lanyard\Contracts\SignInGate;
use Lanyard\Models\Client;
use Lanyard\Subjects\Subjects;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use UnexpectedValueException;

/**
 * Admin roles held just in time (Lanyard\Admin\AdminRoles): eligibility
 * granted, an activation with a reason that ends at its time, the one map
 * of what each role may do over what, and break-glass; and held standing
 * (lanyard.admin.standing_roles), a grant active until it's revoked. Each
 * change is one audit row.
 */
final class AdminRolesTest extends TestCase
{
    use RunsCommands;
    use SignsIn;

    private const string TABLE = 'lanyard_audit_events';

    private const string ROLES = 'lanyard_admin_roles';

    private const string REASON = 'Ticket 4411: add the payroll app';

    private AdminRoles $roles;

    private string $owner;

    private string $ada;

    private string $grace;

    private int $staff;

    private int $engineering;

    private string $payroll;

    private string $wiki;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:00:00', 'UTC'));
        $this->roles = app(AdminRoles::class);
        $this->owner = (string) User::fixture('Olu')->getAuthIdentifier();
        $this->ada = (string) User::fixture('Ada')->getAuthIdentifier();
        $this->grace = (string) User::fixture('Grace')->getAuthIdentifier();
        $this->staff = app(Groups::class)->create('staff', null, null)->id;
        $this->engineering = app(Groups::class)->create('engineering', null, null)->id;
        $this->payroll = $this->registerApp('payroll')->id;
        $this->wiki = $this->registerApp('wiki')->id;
        $this->roles->grant($this->owner, Role::Owner, RoleScope::everything(), null);
        $this->roles->activate($this->owner, Role::Owner, RoleScope::everything(), 60, 'Setting up');
        DB::table(self::TABLE)->delete();
    }

    public function test_a_grant_makes_someone_eligible_with_no_role_active_once_and_writes_one_row(): void
    {
        $this->assertTrue($this->roles->grant($this->ada, Role::AccessAdmin, RoleScope::group($this->staff), $this->owner));
        $this->assertFalse($this->roles->grant($this->ada, Role::AccessAdmin, RoleScope::group($this->staff), $this->owner));
        $this->roles->grant($this->ada, Role::AppAdmin, RoleScope::client($this->payroll), null);

        $this->assertSame([[Role::AccessAdmin, 'group', (string) $this->staff, $this->owner, false], [Role::AppAdmin, 'client', $this->payroll, null, false]], array_map(
            fn ($role) => [$role->role, $role->scope->type, $role->scope->id, $role->grantedBy, $role->isActive()],
            $this->roles->of($this->ada),
        ));
        $this->assertSame([], $this->roles->active($this->ada));
        $this->assertFalse($this->roles->allows($this->ada, Ability::ReadConsole));
        $this->assertSame([
            [$this->owner, 'admin_role_granted', $this->ada, null, $this->staff, ['role' => 'access-admin'], null],
            [null, 'admin_role_granted', $this->ada, $this->payroll, null, ['role' => 'app-admin'], null],
        ], $this->rows());
    }

    public function test_an_activation_lasts_until_its_end_and_the_first_request_after_ends_it_writing_the_ended_row_once(): void
    {
        $this->roles->grant($this->ada, Role::AccessAdmin, RoleScope::everything(), $this->owner);
        DB::table(self::TABLE)->delete();

        $activation = $this->roles->activate($this->ada, Role::AccessAdmin, RoleScope::everything(), 15, '  '.self::REASON.' ');

        $this->assertSame(['2026-11-27 10:00:00', '2026-11-27 10:15:00', self::REASON, false], [
            $activation->activatedAt?->format('Y-m-d H:i:s'), $activation->activeUntil?->format('Y-m-d H:i:s'), $activation->activeReason, $activation->breakGlass,
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:14:59', 'UTC'));
        $this->assertTrue($this->roles->allows($this->ada, Ability::ResetFactors));

        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:15:00', 'UTC'));
        $this->assertFalse($this->roles->allows($this->ada, Ability::ResetFactors));
        $this->assertFalse($this->roles->allows($this->ada, Ability::ReadConsole));
        $this->assertSame([], $this->roles->active($this->ada));
        $this->assertSame(0, $this->runCommand('lanyard:sweep')[0]);

        $this->assertSame([
            [$this->ada, 'admin_role_activated', $this->ada, null, null, ['role' => 'access-admin', 'active_until' => '2026-11-27T10:15:00Z', 'minutes' => 15], self::REASON],
            [null, 'admin_role_ended', $this->ada, null, null, ['role' => 'access-admin', 'active_until' => '2026-11-27T10:15:00Z', 'ended' => 'expired'], null],
        ], $this->rows());
        $this->assertFalse($this->roles->of($this->ada)[0]->isActive());
    }

    public function test_when_the_sweep_ends_an_activation_first_the_next_request_writes_nothing_more(): void
    {
        $this->roles->grant($this->ada, Role::AppAdmin, RoleScope::client($this->payroll), $this->owner);
        $this->roles->activate($this->ada, Role::AppAdmin, RoleScope::client($this->payroll), 15, self::REASON);
        DB::table(self::TABLE)->delete();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:20:00', 'UTC'));

        $this->assertSame(0, $this->runCommand('lanyard:sweep')[0]);
        $this->assertSame(0, $this->runCommand('lanyard:sweep')[0]);
        $this->assertFalse($this->roles->allows($this->ada, Ability::ChangeAppSettings, RoleScope::client($this->payroll)));

        $this->assertSame([
            [null, 'admin_role_ended', $this->ada, $this->payroll, null, ['role' => 'app-admin', 'active_until' => '2026-11-27T10:15:00Z', 'ended' => 'expired'], null],
        ], $this->rows());
    }

    public function test_the_person_or_an_owner_ends_an_activation_early_once_and_after_its_time_it_ended_by_expiry(): void
    {
        foreach ([$this->ada, $this->grace] as $person) {
            $this->roles->grant($person, Role::AccessAdmin, RoleScope::group($this->staff), $this->owner);
            $this->roles->activate($person, Role::AccessAdmin, RoleScope::group($this->staff), 60, self::REASON);
        }

        DB::table(self::TABLE)->delete();

        $this->assertTrue($this->roles->end($this->ada, Role::AccessAdmin, RoleScope::group($this->staff), $this->ada));
        $this->assertFalse($this->roles->end($this->ada, Role::AccessAdmin, RoleScope::group($this->staff), $this->ada));
        $this->assertTrue($this->roles->end($this->grace, Role::AccessAdmin, RoleScope::group($this->staff), $this->owner));
        $this->roles->activate($this->ada, Role::AccessAdmin, RoleScope::group($this->staff), 15, self::REASON);
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:30:00', 'UTC'));
        $this->assertTrue($this->roles->end($this->ada, Role::AccessAdmin, RoleScope::group($this->staff), $this->ada));

        $ended = fn (?string $by, string $until, string $how) => [$by, 'admin_role_ended', $by === $this->owner ? $this->grace : $this->ada, null, $this->staff, ['role' => 'access-admin', 'active_until' => $until, 'ended' => $how], null];
        $this->assertSame([
            $ended($this->ada, '2026-11-27T11:00:00Z', 'early'),
            $ended($this->owner, '2026-11-27T11:00:00Z', 'early'),
            [$this->ada, 'admin_role_activated', $this->ada, null, $this->staff, ['role' => 'access-admin', 'active_until' => '2026-11-27T10:15:00Z', 'minutes' => 15], self::REASON],
            $ended(null, '2026-11-27T10:15:00Z', 'expired'),
        ], $this->rows());
    }

    public function test_an_activation_needs_a_reason_of_at_most_500_characters_on_one_line(): void
    {
        $this->roles->grant($this->ada, Role::AccessAdmin, RoleScope::everything(), $this->owner);
        DB::table(self::TABLE)->delete();

        foreach (['', '   ', "Ticket\n4411", str_repeat('a', 501)] as $reason) {
            $this->assertRefused(fn () => $this->roles->activate($this->ada, Role::AccessAdmin, RoleScope::everything(), 15, $reason), 'reason');
        }

        $this->roles->activate($this->ada, Role::AccessAdmin, RoleScope::everything(), 15, str_repeat('a', 500));
        $this->assertSame(['admin_role_activated'], array_column($this->rows(), 1));
    }

    public function test_an_activation_lasts_at_most_the_longest_set(): void
    {
        $this->roles->grant($this->ada, Role::AccessAdmin, RoleScope::everything(), $this->owner);
        DB::table(self::TABLE)->delete();

        foreach ([0, -15, 241] as $minutes) {
            $this->assertRefused(fn () => $this->roles->activate($this->ada, Role::AccessAdmin, RoleScope::everything(), $minutes, self::REASON), 'minutes');
        }

        $this->assertSame('2026-11-27 14:00:00', $this->roles->activate($this->ada, Role::AccessAdmin, RoleScope::everything(), 240, self::REASON)->activeUntil?->format('Y-m-d H:i:s'));

        config(['lanyard.admin.max_activation' => 60]);
        $this->assertRefused(fn () => $this->roles->activate($this->ada, Role::AccessAdmin, RoleScope::everything(), 61, self::REASON), 'minutes');
        $this->assertSame('2026-11-27 11:00:00', $this->roles->activate($this->ada, Role::AccessAdmin, RoleScope::everything(), 60, self::REASON)->activeUntil?->format('Y-m-d H:i:s'));
        $this->assertCount(2, $this->rows());
    }

    public function test_only_a_role_someone_is_eligible_for_over_that_is_activated(): void
    {
        $this->roles->grant($this->ada, Role::AccessAdmin, RoleScope::group($this->staff), $this->owner);
        DB::table(self::TABLE)->delete();

        $this->assertRefused(fn () => $this->roles->activate($this->ada, Role::AccessAdmin, RoleScope::group($this->engineering), 15, self::REASON), 'role');
        $this->assertRefused(fn () => $this->roles->activate($this->ada, Role::AccessAdmin, RoleScope::everything(), 15, self::REASON), 'role');
        $this->assertRefused(fn () => $this->roles->activate($this->ada, Role::Owner, RoleScope::everything(), 15, self::REASON), 'role');
        $this->assertRefused(fn () => $this->roles->activate($this->grace, Role::AccessAdmin, RoleScope::group($this->staff), 15, self::REASON), 'role');

        $this->assertSame([], $this->rows());
        $this->assertSame([], $this->roles->active($this->ada));
    }

    public function test_an_owner_covers_everything_and_an_app_admin_never_a_group(): void
    {
        $this->assertRefused(fn () => $this->roles->grant($this->ada, Role::Owner, RoleScope::group($this->staff), $this->owner), 'scope');
        $this->assertRefused(fn () => $this->roles->grant($this->ada, Role::Owner, RoleScope::client($this->payroll), $this->owner), 'scope');
        $this->assertRefused(fn () => $this->roles->grant($this->ada, Role::AppAdmin, RoleScope::group($this->staff), $this->owner), 'scope');

        $this->assertSame([], $this->roles->of($this->ada));
        $this->assertSame([], $this->rows());
    }

    /** What each role may do, over what its scope covers. */
    public function test_each_role_may_do_what_the_map_says_over_what_its_scope_covers(): void
    {
        $staff = RoleScope::group($this->staff);
        $engineering = RoleScope::group($this->engineering);
        $app = RoleScope::client($this->payroll);
        $otherApp = RoleScope::client($this->wiki);
        $cases = [
            'app admin over the app' => [Role::AppAdmin, $app, [
                [Ability::ReadConsole, null, true],
                [Ability::ChangeAppSettings, $app, true],
                [Ability::RetryDeliveries, $app, true],
                [Ability::ChangeAppSettings, $otherApp, false],
                [Ability::ChangeAppSettings, null, false],
                [Ability::RegisterApps, null, false],
                [Ability::RetireApps, $app, false],
                [Ability::MakeAppFirstParty, $app, false],
                [Ability::ManageAppAccess, $app, false],
                [Ability::ExportAuditLog, null, false],
            ]],
            'app admin over everything' => [Role::AppAdmin, RoleScope::everything(), [
                [Ability::ChangeAppSettings, $otherApp, true],
                [Ability::RegisterApps, null, true],
                [Ability::RetireApps, $app, true],
                [Ability::MakeAppFirstParty, $app, true],
                [Ability::ManageAppAccess, $app, false],
                [Ability::ManageMembers, $staff, false],
                [Ability::ManageSigningKeys, null, false],
            ]],
            'access admin over the group' => [Role::AccessAdmin, $staff, [
                [Ability::ReadConsole, null, true],
                [Ability::ManageMembers, $staff, true],
                [Ability::ChangeGroupMinimum, $staff, true],
                [Ability::EndSessions, $staff, true],
                [Ability::RunAccessReviews, $staff, true],
                [Ability::ManageMembers, $engineering, false],
                [Ability::ManageAppAccess, $app, false],
                [Ability::ManageGroups, $staff, false],
                [Ability::ResetFactors, null, false],
                [Ability::UnlockAccounts, null, false],
                [Ability::InvitePeople, null, false],
                [Ability::OffboardPeople, null, false],
                [Ability::ChangeAppSettings, $app, false],
            ]],
            'access admin over the app' => [Role::AccessAdmin, $app, [
                [Ability::ManageAppAccess, $app, true],
                [Ability::DecideAccessRequests, $app, true],
                [Ability::RunAccessReviews, $app, true],
                [Ability::DecideAccessRequests, $otherApp, false],
                [Ability::ManageMembers, $staff, false],
                [Ability::ChangeAppSettings, $app, false],
            ]],
            'access admin over everything' => [Role::AccessAdmin, RoleScope::everything(), [
                [Ability::ManageMembers, $engineering, true],
                [Ability::DecideAccessRequests, $otherApp, true],
                [Ability::ManageGroups, null, true],
                [Ability::ResetFactors, null, true],
                [Ability::UnlockAccounts, null, true],
                [Ability::InvitePeople, null, true],
                [Ability::OffboardPeople, null, true],
                [Ability::GrantRoles, null, false],
                [Ability::ExportAuditLog, null, false],
                [Ability::RegisterApps, null, false],
            ]],
            'owner' => [Role::Owner, RoleScope::everything(), array_map(fn (Ability $ability) => [$ability, $staff, true], Ability::cases())],
        ];

        foreach ($cases as $name => [$role, $scope, $expectations]) {
            $person = (string) User::fixture(str_replace(' ', '', ucwords($name)))->getAuthIdentifier();
            $this->roles->grant($person, $role, $scope, $this->owner);
            $this->roles->activate($person, $role, $scope, 15, self::REASON);

            foreach ($expectations as [$ability, $over, $allowed]) {
                $this->assertSame($allowed, $this->roles->allows($person, $ability, $over), "{$name}: {$ability->name} over ".($over === null ? 'nothing in particular' : "{$over->type} {$over->id}"));
            }
        }
    }

    public function test_nobody_acts_on_themselves_an_owner_included(): void
    {
        $this->assertTrue($this->roles->allows($this->owner, Ability::ResetFactors, onPerson: $this->ada));

        foreach ([Ability::ResetFactors, Ability::GrantRoles, Ability::OffboardPeople, Ability::EndSessions] as $ability) {
            $this->assertFalse($this->roles->allows($this->owner, $ability, onPerson: $this->owner), $ability->name);
        }
    }

    public function test_only_an_owner_acts_on_someone_eligible_for_an_admin_role_even_with_none_active(): void
    {
        $this->roles->grant($this->ada, Role::AccessAdmin, RoleScope::everything(), $this->owner);
        $this->roles->activate($this->ada, Role::AccessAdmin, RoleScope::everything(), 60, self::REASON);
        $this->roles->grant($this->grace, Role::AppAdmin, RoleScope::client($this->payroll), $this->owner);
        $plain = (string) User::fixture('Lin')->getAuthIdentifier();

        $this->assertSame([], $this->roles->active($this->grace));
        $this->assertTrue($this->roles->allows($this->ada, Ability::ResetFactors, onPerson: $plain));
        $this->assertFalse($this->roles->allows($this->ada, Ability::ResetFactors, onPerson: $this->grace));
        $this->assertFalse($this->roles->allows($this->ada, Ability::ManageMembers, RoleScope::group($this->staff), $this->grace));
        $this->assertFalse($this->roles->allows($this->ada, Ability::ResetFactors, onPerson: $this->owner));
        $this->assertTrue($this->roles->allows($this->owner, Ability::ResetFactors, onPerson: $this->grace));
        $this->assertTrue($this->roles->allows($this->owner, Ability::ResetFactors, onPerson: $this->ada));

        $this->roles->end($this->owner, Role::Owner, RoleScope::everything(), $this->owner);
        $this->assertFalse($this->roles->allows($this->owner, Ability::ResetFactors, onPerson: $this->grace));
    }

    public function test_revoking_ends_the_eligibility_and_its_activation_with_it(): void
    {
        $this->roles->grant($this->ada, Role::AccessAdmin, RoleScope::client($this->payroll), $this->owner);
        $this->roles->activate($this->ada, Role::AccessAdmin, RoleScope::client($this->payroll), 60, self::REASON);
        $this->roles->grant($this->grace, Role::AppAdmin, RoleScope::everything(), $this->owner);
        DB::table(self::TABLE)->delete();

        $this->assertTrue($this->roles->revoke($this->ada, Role::AccessAdmin, RoleScope::client($this->payroll), $this->owner));
        $this->assertFalse($this->roles->revoke($this->ada, Role::AccessAdmin, RoleScope::client($this->payroll), $this->owner));
        $this->assertTrue($this->roles->revoke($this->grace, Role::AppAdmin, RoleScope::everything(), null));

        $this->assertFalse($this->roles->allows($this->ada, Ability::ManageAppAccess, RoleScope::client($this->payroll)));
        $this->assertSame([], $this->roles->of($this->ada));
        $this->assertSame([
            [$this->owner, 'admin_role_revoked', $this->ada, $this->payroll, null, ['role' => 'access-admin', 'active_until' => '2026-11-27T11:00:00Z'], null],
            [null, 'admin_role_revoked', $this->grace, null, null, ['role' => 'app-admin'], null],
        ], $this->rows());
    }

    public function test_forgetting_a_person_revokes_every_role_of_theirs_with_a_row_each(): void
    {
        $this->roles->grant($this->ada, Role::AccessAdmin, RoleScope::group($this->staff), $this->owner);
        $this->roles->activate($this->ada, Role::AccessAdmin, RoleScope::group($this->staff), 60, self::REASON);
        $this->roles->grant($this->ada, Role::AppAdmin, RoleScope::everything(), $this->owner);
        $this->roles->grant($this->grace, Role::AppAdmin, RoleScope::everything(), $this->owner);
        DB::table(self::TABLE)->delete();

        app(Subjects::class)->forget($this->ada);

        $this->assertSame([], DB::table(self::ROLES)->where('user_id', $this->ada)->get()->all());
        $this->assertCount(1, $this->roles->of($this->grace));
        $this->assertSame([
            [null, 'admin_role_revoked', $this->ada, null, $this->staff, ['role' => 'access-admin', 'active_until' => '2026-11-27T11:00:00Z'], null],
            [null, 'admin_role_revoked', $this->ada, null, null, ['role' => 'app-admin'], null],
        ], $this->rows());
    }

    public function test_deleting_a_group_revokes_every_role_over_it_with_a_row_each(): void
    {
        $this->roles->grant($this->ada, Role::AccessAdmin, RoleScope::group($this->engineering), $this->owner);
        $this->roles->grant($this->grace, Role::AccessAdmin, RoleScope::group($this->engineering), $this->owner);
        $this->roles->grant($this->grace, Role::AccessAdmin, RoleScope::group($this->staff), $this->owner);
        DB::table(self::TABLE)->delete();

        app(Groups::class)->delete('engineering', $this->owner);

        $this->assertSame([], $this->roles->of($this->ada));
        $this->assertSame([$this->staff], array_map(fn (AdminRole $role) => $role->scope->groupId(), $this->roles->of($this->grace)));
        $this->assertSame([
            [$this->owner, 'admin_role_revoked', $this->ada, null, $this->engineering, ['role' => 'access-admin'], null],
            [$this->owner, 'admin_role_revoked', $this->grace, null, $this->engineering, ['role' => 'access-admin'], null],
        ], array_values(array_filter($this->rows(), fn (array $row) => $row[1] === 'admin_role_revoked')));
    }

    public function test_retiring_an_app_revokes_every_role_over_it_with_a_row_each(): void
    {
        $this->roles->grant($this->ada, Role::AppAdmin, RoleScope::client($this->payroll), $this->owner);
        $this->roles->activate($this->ada, Role::AppAdmin, RoleScope::client($this->payroll), 60, self::REASON);
        $this->roles->grant($this->grace, Role::AppAdmin, RoleScope::client($this->payroll), $this->owner);
        $this->roles->grant($this->grace, Role::AppAdmin, RoleScope::client($this->wiki), $this->owner);
        DB::table(self::TABLE)->delete();

        app(Clients::class)->retire(Client::query()->findOrFail($this->payroll), $this->owner);

        $this->assertSame([], $this->roles->of($this->ada));
        $this->assertFalse($this->roles->allows($this->ada, Ability::ReadConsole));
        $this->assertSame([$this->wiki], array_map(fn (AdminRole $role) => $role->scope->clientId(), $this->roles->of($this->grace)));
        $this->assertSame([
            [$this->owner, 'admin_role_revoked', $this->ada, $this->payroll, null, ['role' => 'app-admin', 'active_until' => '2026-11-27T11:00:00Z'], null],
            [$this->owner, 'admin_role_revoked', $this->grace, $this->payroll, null, ['role' => 'app-admin'], null],
        ], array_values(array_filter($this->rows(), fn (array $row) => $row[1] === 'admin_role_revoked')));
    }

    public function test_a_role_row_of_a_scope_type_it_doesnt_know_is_refused_never_read_as_everything(): void
    {
        DB::table(self::ROLES)->insert([
            'user_id' => $this->ada,
            'role' => Role::Owner->value,
            'scope_type' => 'department',
            'scope_id' => '7',
            'break_glass' => false,
            'created_at' => now(),
            'activated_at' => now(),
            'active_until' => now()->addHour(),
            'active_reason' => self::REASON,
        ]);

        $this->expectException(UnexpectedValueException::class);
        $this->roles->allows($this->ada, Ability::GrantRoles);
    }

    public function test_someone_the_host_no_longer_lets_sign_in_is_refused_a_grant_an_activation_and_break_glass(): void
    {
        $this->roles->grant($this->ada, Role::Owner, RoleScope::everything(), $this->owner);
        DB::table(self::TABLE)->delete();
        $disabled = $this->ada;
        $this->app->instance(SignInGate::class, new class($disabled) implements SignInGate
        {
            public function __construct(private string $disabled) {}

            public function allowsSignIn(Authenticatable $person): bool
            {
                return (string) $person->getAuthIdentifier() !== $this->disabled;
            }
        });
        $roles = app(AdminRoles::class);

        $this->assertRefused(fn () => $roles->grant($this->ada, Role::AccessAdmin, RoleScope::everything(), $this->owner), 'person');
        $this->assertRefused(fn () => $roles->activate($this->ada, Role::Owner, RoleScope::everything(), 15, self::REASON), 'person');
        $this->assertRefused(fn () => $roles->breakGlass($this->ada, self::REASON), 'person');
        $this->assertRefused(fn () => $roles->grant('999999', Role::AccessAdmin, RoleScope::everything(), $this->owner), 'person');
        $this->assertTrue($roles->grant($this->grace, Role::AccessAdmin, RoleScope::everything(), $this->owner));

        $this->assertSame([], $roles->active($this->ada));
        $this->assertSame(['admin_role_granted'], array_column($this->rows(), 1));
    }

    public function test_break_glass_needs_owner_eligibility_and_a_reason(): void
    {
        $log = Log::spy();
        $this->roles->grant($this->ada, Role::AccessAdmin, RoleScope::everything(), $this->owner);
        DB::table(self::TABLE)->delete();
        $roles = app(AdminRoles::class);

        $this->assertRefused(fn () => $roles->breakGlass($this->ada, self::REASON), 'person');
        $this->assertRefused(fn () => $roles->breakGlass($this->grace, self::REASON), 'person');
        $this->roles->grant($this->grace, Role::Owner, RoleScope::everything(), null);
        $this->assertRefused(fn () => $roles->breakGlass($this->grace, ' '), 'reason');

        $this->assertSame([], $roles->active($this->ada));
        $this->assertSame([], $roles->active($this->grace));
        $this->assertSame(['admin_role_granted'], array_column($this->rows(), 1));
        $log->shouldNotHaveReceived('alert');
    }

    public function test_break_glass_makes_an_eligible_owner_one_for_an_hour_with_its_own_row_and_an_alert(): void
    {
        $log = Log::spy();
        $this->roles->grant($this->ada, Role::Owner, RoleScope::everything(), null);
        DB::table(self::TABLE)->delete();

        $activation = app(AdminRoles::class)->breakGlass($this->ada, self::REASON);

        $this->assertSame([true, '2026-11-27 11:00:00', self::REASON], [$activation->breakGlass, $activation->activeUntil?->format('Y-m-d H:i:s'), $activation->activeReason]);
        $this->assertTrue($this->roles->allows($this->ada, Ability::GrantRoles));
        $this->assertTrue($this->roles->active($this->ada)[0]->breakGlass);
        $log->shouldHaveReceived('alert')->once()->with('Break-glass owner access for user {user_id} until {active_until}: {reason}', ['user_id' => $this->ada, 'active_until' => '2026-11-27T11:00:00Z', 'reason' => self::REASON]);

        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:59:59', 'UTC'));
        $this->assertTrue($this->roles->allows($this->ada, Ability::GrantRoles));
        $this->travelTo(CarbonImmutable::parse('2026-11-27 11:00:00', 'UTC'));
        $this->assertFalse($this->roles->allows($this->ada, Ability::GrantRoles));
        $this->assertFalse($this->roles->of($this->ada)[0]->breakGlass);

        $this->assertSame([
            [null, 'break_glass_activated', $this->ada, null, null, ['role' => 'owner', 'active_until' => '2026-11-27T11:00:00Z'], self::REASON],
            [null, 'admin_role_ended', $this->ada, null, null, ['role' => 'owner', 'active_until' => '2026-11-27T11:00:00Z', 'ended' => 'expired'], null],
        ], $this->rows());
    }

    public function test_standing_roles_make_a_grant_an_active_role_until_it_is_revoked_with_nothing_to_activate(): void
    {
        $log = Log::spy();
        $this->roles->end($this->owner, Role::Owner, RoleScope::everything(), $this->owner);
        DB::table(self::TABLE)->delete();
        config(['lanyard.admin.standing_roles' => true]);
        $roles = app(AdminRoles::class);
        $plain = (string) User::fixture('Lin')->getAuthIdentifier();

        $roles->grant($this->ada, Role::AccessAdmin, RoleScope::group($this->staff), $this->owner);

        $this->assertSame([[true, true, null]], array_map(fn (AdminRole $role) => [$role->standing, $role->isActive(), $role->activeUntil], $roles->of($this->ada)));
        $this->assertTrue($roles->allows($this->ada, Ability::ManageMembers, RoleScope::group($this->staff), $plain));
        $this->assertFalse($roles->allows($this->ada, Ability::ManageMembers, RoleScope::group($this->engineering)));
        $this->assertFalse($roles->allows($this->ada, Ability::ManageMembers, RoleScope::group($this->staff), $this->owner));
        $this->assertTrue($roles->allows($this->owner, Ability::ResetFactors, onPerson: $this->ada));
        $this->assertRefused(fn () => $roles->activate($this->ada, Role::AccessAdmin, RoleScope::group($this->staff), 15, self::REASON), 'role');
        $this->assertRefused(fn () => $roles->breakGlass($this->owner, self::REASON), 'person');
        $this->assertFalse($roles->end($this->ada, Role::AccessAdmin, RoleScope::group($this->staff), $this->owner));

        $this->assertTrue($roles->revoke($this->ada, Role::AccessAdmin, RoleScope::group($this->staff), $this->owner));
        $this->assertFalse($roles->allows($this->ada, Ability::ReadConsole));
        $this->assertSame([
            [$this->owner, 'admin_role_granted', $this->ada, null, $this->staff, ['role' => 'access-admin'], null],
            [$this->owner, 'admin_role_revoked', $this->ada, null, $this->staff, ['role' => 'access-admin'], null],
        ], $this->rows());
        $log->shouldNotHaveReceived('alert');
    }

    public function test_switching_to_standing_roles_lets_a_running_activation_end_at_its_time_and_switching_back_leaves_grants_eligible(): void
    {
        config(['lanyard.admin.standing_roles' => true]);
        $this->roles->grant($this->ada, Role::AccessAdmin, RoleScope::everything(), $this->owner);
        DB::table(self::TABLE)->delete();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 11:00:00', 'UTC'));

        $this->assertSame(0, $this->runCommand('lanyard:sweep')[0]);
        $this->assertTrue($this->roles->allows($this->owner, Ability::GrantRoles));
        $this->assertTrue($this->roles->allows($this->ada, Ability::ReadConsole));
        $this->assertSame([
            [null, 'admin_role_ended', $this->owner, null, null, ['role' => 'owner', 'active_until' => '2026-11-27T11:00:00Z', 'ended' => 'expired'], null],
        ], $this->rows());

        config(['lanyard.admin.standing_roles' => false]);
        $this->assertFalse($this->roles->allows($this->ada, Ability::ReadConsole));
        $this->assertFalse($this->roles->allows($this->owner, Ability::ReadConsole));
    }

    public function test_with_standing_roles_end_still_ends_an_activation_from_before_the_switch_early(): void
    {
        config(['lanyard.admin.standing_roles' => true]);

        $this->assertTrue($this->roles->end($this->owner, Role::Owner, RoleScope::everything(), $this->owner));
        $this->assertFalse($this->roles->end($this->owner, Role::Owner, RoleScope::everything(), $this->owner));
        $this->assertTrue($this->roles->allows($this->owner, Ability::GrantRoles));
        $this->assertSame([
            [$this->owner, 'admin_role_ended', $this->owner, null, null, ['role' => 'owner', 'active_until' => '2026-11-27T11:00:00Z', 'ended' => 'early'], null],
        ], $this->rows());
    }

    public function test_a_published_admin_config_without_standing_roles_stays_just_in_time(): void
    {
        config(['lanyard.admin' => ['max_activation' => 240]]);
        $this->roles->grant($this->ada, Role::AccessAdmin, RoleScope::everything(), $this->owner);

        $this->assertFalse($this->roles->of($this->ada)[0]->isActive());
        $this->assertFalse($this->roles->allows($this->ada, Ability::ReadConsole));
    }

    /**
     * Standing roles make every grant power, so only true turns them on: a
     * value meant as off, or any other, leaves roles just in time.
     */
    #[TestWith(['true', true])]
    #[TestWith(['(true)', true])]
    #[TestWith(['false', false])]
    #[TestWith(['off', false])]
    #[TestWith(['no', false])]
    #[TestWith(['0', false])]
    #[TestWith(['1', false])]
    #[TestWith(['', false])]
    public function test_only_true_turns_standing_roles_on(string $env, bool $standing): void
    {
        $saved = $_SERVER;
        $_SERVER['LANYARD_ADMIN_STANDING_ROLES'] = $env;

        try {
            $this->assertSame($standing, (require __DIR__.'/../../config/lanyard.php')['admin']['standing_roles']);
        } finally {
            $_SERVER = $saved;
        }
    }

    /** @param  callable(): mixed  $call */
    private function assertRefused(callable $call, string $field): void
    {
        try {
            $call();
        } catch (ValidationException $refusal) {
            $this->assertSame([$field], array_keys($refusal->errors()));

            return;
        }

        $this->fail("Not refused ({$field}).");
    }

    /** @return list<array{0: ?string, 1: string, 2: ?string, 3: ?string, 4: ?int, 5: array<string, mixed>, 6: ?string}> each row's actor, action, person, client, group, details and reason, oldest first */
    private function rows(): array
    {
        return array_values(DB::table(self::TABLE)->orderBy('id')->get()->map(fn (object $row) => [
            $row->actor_id,
            $row->action,
            $row->user_id,
            $row->client_id,
            $row->group_id === null ? null : (int) $row->group_id,
            json_decode((string) $row->details, true),
            $row->reason,
        ])->all());
    }
}
