<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Lanyard\Subjects\Subjects;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;

/**
 * A deleted user's subjects and grants go with them, and only theirs: the
 * guard's model deleted on another connection is someone else with the
 * same ID, and their subjects stay. So does whatever admin role they may
 * take.
 */
final class ForgetDeletedUsersTest extends TestCase
{
    use SignsIn;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.connections.other', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    }

    public function test_only_the_guards_own_record_takes_its_subjects_with_it(): void
    {
        Schema::connection('other')->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->timestamps();
        });
        $ada = User::fixture('Ada');
        app(Subjects::class)->grant($this->registerApp('app'), $ada);
        // Ada's ID given outright: on PostgreSQL and MySQL the users table's IDs don't restart with each test.
        $elsewhere = (new User)->setConnection('other')->newQuery()->forceCreate(['id' => $ada->getKey(), 'name' => 'Mallory', 'email' => 'mallory@other.test', 'password' => 'password']);
        $this->assertSame($ada->getKey(), $elsewhere->getKey());

        $elsewhere->delete();

        $this->assertTrue(DB::table('lanyard_subjects')->where('user_id', (string) $ada->getKey())->exists());

        $ada->delete();

        $this->assertFalse(DB::table('lanyard_subjects')->where('user_id', (string) $ada->getKey())->exists());
    }

    public function test_a_deleted_user_may_take_no_admin_role_and_the_audit_log_says_so(): void
    {
        $ada = User::fixture('Ada');
        $adaId = (string) $ada->getKey();
        $roles = app(AdminRoles::class);
        $roles->grant($adaId, Role::Owner, RoleScope::everything(), null);
        $roles->grant($adaId, Role::AccessAdmin, RoleScope::group(7), null);
        $grace = (string) User::fixture('Grace')->getKey();
        $roles->grant($grace, Role::Owner, RoleScope::everything(), null);

        $ada->delete();

        $this->assertFalse(DB::table('lanyard_admin_roles')->where('user_id', $adaId)->exists());
        $this->assertCount(1, $roles->of($grace));
        $this->assertSame(2, DB::table('lanyard_audit_events')->where(['action' => 'admin_role_revoked', 'user_id' => $adaId, 'actor_id' => null])->count());
    }

    public function test_deleting_a_user_reads_their_admin_roles_once(): void
    {
        $ada = User::fixture('Ada');
        $adaId = (string) $ada->getKey();
        $roles = app(AdminRoles::class);
        $roles->grant($adaId, Role::Owner, RoleScope::everything(), null);
        $roles->grant($adaId, Role::AccessAdmin, RoleScope::group(7), null);

        $readsOfAllTheirRoles = 0;
        DB::listen(function (QueryExecuted $query) use (&$readsOfAllTheirRoles, $adaId) {
            $readsOfAllTheirRoles += str_contains($query->sql, 'lanyard_admin_roles') && $query->bindings === [$adaId] ? 1 : 0;
        });

        $ada->delete();

        $this->assertSame(1, $readsOfAllTheirRoles);
    }
}
