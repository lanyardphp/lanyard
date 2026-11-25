<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Lanyard\Laravel\Proof;
use Lanyard\Laravel\Proofs;
use Lanyard\Laravel\Tests\Fixtures\Staff;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;

/**
 * Lanyard's guard on a database provider, beside a second one on the staff
 * table: both give GenericUser, so only the record the guard's provider
 * loads for an ID is the guard's person. A staff row with the same ID proves
 * nothing and changes no credential of theirs.
 */
final class DatabaseProvidersTest extends TestCase
{
    use SignsIn;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.providers.users', ['driver' => 'database', 'table' => 'users']);
        $app['config']->set('auth.providers.staff', ['driver' => 'database', 'table' => 'staff']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Staff::createTable();
    }

    public function test_a_proof_for_another_tables_user_with_the_same_id_lands_nowhere(): void
    {
        $ada = User::fixture('Ada');
        $this->staffWithIdOf($ada);
        $this->signIn($ada);

        app(Proofs::class)->record($this->staffMember($ada->getKey()), Proof::oneTimeCode());

        $this->assertNull($this->hostSession()->proofs);

        app(Proofs::class)->record($this->webPerson($ada->getKey()), Proof::oneTimeCode());

        $this->assertNotNull($this->hostSession()->proofs, 'The guard\'s own person still proves it.');
    }

    public function test_a_reset_is_reported_only_for_the_guards_own_record(): void
    {
        $ada = User::fixture('Ada');
        $this->staffWithIdOf($ada);
        $this->streamedAppFor($ada);

        event(new PasswordReset($this->staffMember($ada->getKey())));

        $this->assertSame([], $this->credentialChanges());

        // As a broker's reset fires it: loaded before its new password, "remember me" token and updated_at were saved.
        $before = $this->webPerson($ada->getKey());
        DB::table('users')->where('id', $ada->getKey())->update(['password' => bcrypt('a-new-password'), 'remember_token' => 'a-new-token', 'updated_at' => now()->addMinute()]);
        event(new PasswordReset($before));

        $this->assertSame([['password', 'update']], $this->credentialChanges());
    }

    /** Given the web person's ID outright: on PostgreSQL and MySQL a table's IDs don't restart with each test. */
    private function staffWithIdOf(User $person): void
    {
        Staff::query()->create(['id' => $person->getKey(), 'email' => 'one@staff.test', 'password' => 'staff-password']);
    }

    private function webPerson(int $id): GenericUser
    {
        $user = Auth::createUserProvider('users')?->retrieveById($id);

        return $user instanceof GenericUser ? $user : $this->fail('No web person '.$id);
    }

    private function staffMember(int $id): GenericUser
    {
        $user = Auth::createUserProvider('staff')?->retrieveById($id);

        return $user instanceof GenericUser ? $user : $this->fail('No staff member '.$id);
    }
}
