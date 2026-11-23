<?php

namespace Lanyard\Laravel\Tests\Feature;

use Lanyard\Access\Access;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Models\AccessRequest;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Laravel\Tests\Fixtures\SoftDeletingUser;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;
use Lanyard\Subjects\Subjects;

/**
 * A host whose user model soft deletes: trashing someone signs them out
 * everywhere at once, as on Keyring, while their subjects stay until a
 * force delete, so a restored person is the same person to every app.
 */
final class SoftDeletedUserTest extends TestCase
{
    use SignsIn;

    public function test_trashing_someone_ends_their_sessions_and_keeps_their_subjects_until_a_force_delete(): void
    {
        $app = $this->registerApp('app');
        $user = SoftDeletingUser::fixture();
        $this->signIn($user);
        $signIn = $this->signInTo($app);
        $subject = app(Subjects::class)->of($app, $user);

        $user->delete();

        $this->assertEnded([$signIn]);
        $this->assertSame($subject, app(Subjects::class)->of($app, $user));
        $this->assertDatabaseHas('lanyard_subjects', ['user_id' => (string) $user->getKey()]);

        $user->forceDelete();

        $this->assertDatabaseMissing('lanyard_subjects', ['user_id' => (string) $user->getKey()]);
    }

    public function test_trashing_someone_keeps_their_access_for_a_restore_until_a_force_delete(): void
    {
        $app = $this->registerApp('app');
        // Admitting only those assigned, so access after the restore comes through the kept rows.
        $app->forceFill(['access' => ClientAccess::Assigned])->save();
        $user = SoftDeletingUser::fixture();
        $id = (string) $user->getKey();
        $staff = Group::query()->forceCreate(['name' => 'staff', 'display_name' => 'Staff']);
        GroupMember::query()->forceCreate(['group_id' => $staff->id, 'user_id' => $id]);
        ClientAssignment::query()->forceCreate(['client_id' => $app->id, 'user_id' => $id]);
        AccessRequest::query()->forceCreate(['client_id' => $app->id, 'user_id' => $id]);
        $tables = ['lanyard_group_members', 'lanyard_client_assignments', 'lanyard_access_requests'];

        $user->delete();

        foreach ($tables as $table) {
            $this->assertDatabaseHas($table, ['user_id' => $id]);
        }

        $user->restore();
        $this->assertTrue(app(Access::class)->mayUse($id, $app));
        $this->assertFalse(app(Access::class)->mayUse('someone-else', $app));

        $user->forceDelete();

        foreach ($tables as $table) {
            $this->assertDatabaseMissing($table, ['user_id' => $id]);
        }
        $this->assertDatabaseHas('lanyard_groups', ['name' => 'staff']);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.providers.users.model', SoftDeletingUser::class);
    }
}
