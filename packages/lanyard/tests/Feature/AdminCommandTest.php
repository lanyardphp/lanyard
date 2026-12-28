<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Lanyard\Access\Groups;
use Lanyard\Access\Models\Group;
use Lanyard\Admin\Ability;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;

/**
 * lanyard:admin grants, revokes and lists admin eligibility from the shell
 * (the first owner's), and lanyard:break-glass makes an eligible owner one
 * for an hour (refused when roles are standing), both through
 * Lanyard\Admin\AdminRoles, with a null actor.
 */
final class AdminCommandTest extends TestCase
{
    use RunsCommands;
    use SignsIn;

    private const string TABLE = 'lanyard_audit_events';

    private User $ada;

    private string $payroll;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:00:00', 'UTC'));
        $this->ada = User::fixture('Ada');
        app(Groups::class)->create('staff', null, null);
        $this->payroll = $this->registerApp('payroll')->id;
        DB::table(self::TABLE)->delete();
    }

    public function test_grant_makes_someone_eligible_over_everything_a_group_or_a_client_and_again_changes_nothing(): void
    {
        $email = $this->ada->email;

        $this->assertSame([0, ["INFO  \"{$email}\" may now take owner over everything."]], $this->runCommand('lanyard:admin', ['action' => 'grant', 'person' => $email, 'role' => 'owner']));
        $this->assertSame([0, ["INFO  \"{$email}\" could already take owner over everything."]], $this->runCommand('lanyard:admin', ['action' => 'grant', 'person' => $email, 'role' => 'owner']));
        $this->assertSame([0, ["INFO  \"{$email}\" may now take access-admin over group \"staff\"."]], $this->runCommand('lanyard:admin', ['action' => 'grant', 'person' => $email, 'role' => 'access-admin', '--group' => 'staff']));
        $this->assertSame([0, ["INFO  \"{$email}\" may now take app-admin over client \"{$this->payroll}\"."]], $this->runCommand('lanyard:admin', ['action' => 'grant', 'person' => $email, 'role' => 'app-admin', '--client' => $this->payroll]));

        $id = (string) $this->ada->getAuthIdentifier();
        $this->assertSame([[Role::Owner, 'everything', ''], [Role::AccessAdmin, 'group', (string) app(Groups::class)->named('staff')->id], [Role::AppAdmin, 'client', $this->payroll]], array_map(
            fn ($role) => [$role->role, $role->scope->type, $role->scope->id],
            app(AdminRoles::class)->of($id),
        ));
        $this->assertSame([[null, 'admin_role_granted', $id], [null, 'admin_role_granted', $id], [null, 'admin_role_granted', $id]], $this->rows());
    }

    public function test_grant_and_revoke_refuse_what_they_cant_do_with_the_option_to_change(): void
    {
        $email = $this->ada->email;
        $grant = ['action' => 'grant', 'person' => $email];

        $this->assertSame([1, ['ERROR  The role is owner, app-admin or access-admin, not "admin" (role).']], $this->runCommand('lanyard:admin', [...$grant, 'role' => 'admin']));
        $this->assertSame([1, ['ERROR  An owner covers everything, never one group or app (--group, --client).']], $this->runCommand('lanyard:admin', [...$grant, 'role' => 'owner', '--group' => 'staff']));
        $this->assertSame([1, ['ERROR  An app admin covers every app or one, never a group (--group, --client).']], $this->runCommand('lanyard:admin', [...$grant, 'role' => 'app-admin', '--group' => 'staff']));
        $this->assertSame([1, ['ERROR  Narrow it to a group or a client, not both (--group, --client).']], $this->runCommand('lanyard:admin', [...$grant, 'role' => 'access-admin', '--group' => 'staff', '--client' => $this->payroll]));
        $this->assertSame([1, ['ERROR  There is no group "qa" (--group).']], $this->runCommand('lanyard:admin', [...$grant, 'role' => 'access-admin', '--group' => 'qa']));
        $this->assertSame([1, ['ERROR  There is no client "nope" (--client).']], $this->runCommand('lanyard:admin', [...$grant, 'role' => 'access-admin', '--client' => 'nope']));
        $this->assertSame([1, ['ERROR  Nobody signs in as "nobody@example.test" (person).']], $this->runCommand('lanyard:admin', ['action' => 'grant', 'person' => 'nobody@example.test', 'role' => 'owner']));
        $this->assertSame([1, ['ERROR  Name the person, by what they sign in with (person).']], $this->runCommand('lanyard:admin', ['action' => 'revoke']));
        $this->assertSame([1, ['ERROR  The action is grant, revoke or list, not "give" (action).']], $this->runCommand('lanyard:admin', ['action' => 'give']));

        $this->assertSame([], app(AdminRoles::class)->all());
        $this->assertSame([], $this->rows());
    }

    public function test_revoke_ends_eligibility_once(): void
    {
        $id = (string) $this->ada->getAuthIdentifier();
        app(AdminRoles::class)->grant($id, Role::AccessAdmin, RoleScope::client($this->payroll), null);
        DB::table(self::TABLE)->delete();
        $revoke = ['action' => 'revoke', 'person' => $this->ada->email, 'role' => 'access-admin', '--client' => $this->payroll];

        $this->assertSame([0, ["INFO  \"{$this->ada->email}\" may no longer take access-admin over client \"{$this->payroll}\"."]], $this->runCommand('lanyard:admin', $revoke));
        $this->assertSame([0, ["INFO  \"{$this->ada->email}\" couldn't take access-admin over client \"{$this->payroll}\"."]], $this->runCommand('lanyard:admin', $revoke));

        $this->assertSame([], app(AdminRoles::class)->of($id));
        $this->assertSame([[null, 'admin_role_revoked', $id]], $this->rows());
    }

    public function test_list_shows_everyones_roles_or_one_persons_with_an_active_ones_end(): void
    {
        $roles = app(AdminRoles::class);
        $ada = (string) $this->ada->getAuthIdentifier();
        $grace = User::fixture('Grace');
        $roles->grant($ada, Role::Owner, RoleScope::everything(), null);
        $roles->grant((string) $grace->getAuthIdentifier(), Role::AccessAdmin, RoleScope::group(app(Groups::class)->named('staff')->id), $ada);
        $roles->activate((string) $grace->getAuthIdentifier(), Role::AccessAdmin, RoleScope::group(app(Groups::class)->named('staff')->id), 15, 'Reviewing staff');

        $this->assertSame([0, ['INFO  Nobody may take an admin role.']], $this->runCommand('lanyard:admin', ['action' => 'list', 'person' => User::fixture('Lin')->email]));
        [$exitCode, $lines] = $this->runCommand('lanyard:admin', ['action' => 'list']);

        $this->assertSame(0, $exitCode);
        $this->assertSame([
            "| {$ada} | owner | everything | | an operator |",
            "| {$grace->getAuthIdentifier()} | access-admin | group \"staff\" | 2026-11-27T10:15:00Z | {$ada} |",
        ], $this->tableRows($lines));
        $this->assertSame(["| {$ada} | owner | everything | | an operator |"], $this->tableRows($this->runCommand('lanyard:admin', ['action' => 'list', 'person' => $this->ada->email])[1]));
    }

    public function test_list_reads_the_groups_once_however_many_roles_name_one(): void
    {
        $groups = app(Groups::class);
        $grace = (string) User::fixture('Grace')->getAuthIdentifier();

        $groups->create('sales', null, null);
        $groups->create('support', null, null);

        foreach (['staff', 'sales', 'support'] as $name) {
            app(AdminRoles::class)->grant($grace, Role::AccessAdmin, RoleScope::group($groups->named($name)->id), null);
        }

        $table = (new Group)->getTable();
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads, $table) {
            $reads += str_contains($query->sql, $table) ? 1 : 0;
        });

        [$exitCode, $lines] = $this->runCommand('lanyard:admin', ['action' => 'list']);

        $this->assertSame(0, $exitCode);
        $this->assertCount(3, $this->tableRows($lines));
        $this->assertSame(1, $reads);
    }

    public function test_break_glass_makes_an_eligible_owner_one_for_an_hour_and_says_the_console_still_asks_for_a_verification(): void
    {
        Log::spy();
        $id = (string) $this->ada->getAuthIdentifier();
        app(AdminRoles::class)->grant($id, Role::Owner, RoleScope::everything(), null);
        DB::table(self::TABLE)->delete();

        $this->assertSame([0, [
            "WARN  \"{$this->ada->email}\" is an owner until 2026-11-27T11:00:00Z.",
            'The console still asks them to sign in with a second factor and to verify again before it lets them in.',
        ]], $this->runCommand('lanyard:break-glass', ['person' => $this->ada->email, '--reason' => 'Every other owner is away']));

        $this->assertTrue(app(AdminRoles::class)->allows($id, Ability::GrantRoles));
        $this->assertSame([[null, 'break_glass_activated', $id]], $this->rows());
        $this->assertSame('Every other owner is away', DB::table(self::TABLE)->value('reason'));
    }

    public function test_break_glass_refuses_without_a_reason_or_owner_eligibility(): void
    {
        $grace = User::fixture('Grace');
        app(AdminRoles::class)->grant((string) $grace->getAuthIdentifier(), Role::Owner, RoleScope::everything(), null);
        DB::table(self::TABLE)->delete();

        $this->assertSame([1, ['ERROR  They aren\'t eligible to be an owner (person).']], $this->runCommand('lanyard:break-glass', ['person' => $this->ada->email, '--reason' => 'Every other owner is away']));
        $this->assertSame([1, ['ERROR  Give a reason (--reason).']], $this->runCommand('lanyard:break-glass', ['person' => $grace->email]));
        $this->assertSame([1, ['ERROR  Nobody signs in as "nobody@example.test" (person).']], $this->runCommand('lanyard:break-glass', ['person' => 'nobody@example.test', '--reason' => 'Every other owner is away']));

        $this->assertSame([], app(AdminRoles::class)->active((string) $grace->getAuthIdentifier()));
        $this->assertSame([], $this->rows());
    }

    public function test_with_standing_roles_the_list_says_standing_and_break_glass_is_refused(): void
    {
        config(['lanyard.admin.standing_roles' => true]);
        $id = (string) $this->ada->getAuthIdentifier();
        app(AdminRoles::class)->grant($id, Role::Owner, RoleScope::everything(), null);
        DB::table(self::TABLE)->delete();

        $this->assertSame(["| {$id} | owner | everything | standing | an operator |"], $this->tableRows($this->runCommand('lanyard:admin', ['action' => 'list'])[1]));
        $this->assertSame([1, ['ERROR  Admin roles are standing here (lanyard.admin.standing_roles), so someone eligible to be an owner is one already (person).']], $this->runCommand('lanyard:break-glass', ['person' => $this->ada->email, '--reason' => 'Every other owner is away']));

        $this->assertSame([], $this->rows());
    }

    /**
     * @param  list<string>  $lines
     * @return list<string> a table's rows, the header left out, each run of spaces one
     */
    private function tableRows(array $lines): array
    {
        return array_values(array_map(
            fn (string $line) => (string) preg_replace('/ +/', ' ', $line),
            array_filter($lines, fn (string $line) => str_starts_with($line, '|') && ! str_contains($line, 'User ID')),
        ));
    }

    /** @return list<array{0: ?string, 1: string, 2: ?string}> each row's actor, action and person, oldest first */
    private function rows(): array
    {
        return array_values(DB::table(self::TABLE)->orderBy('id')->get()->map(fn (object $row) => [$row->actor_id, $row->action, $row->user_id])->all());
    }
}
