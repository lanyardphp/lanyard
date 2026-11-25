<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lanyard\Subjects\Subjects;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;

/**
 * A deleted user's subjects and grants go with them, and only theirs: the
 * guard's model deleted on another connection is someone else with the
 * same ID, and their subjects stay.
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
}
