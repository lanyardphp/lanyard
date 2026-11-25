<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Lanyard\Laravel\LaravelSessions;
use Lanyard\Laravel\Proof;
use Lanyard\Laravel\Proofs;
use Lanyard\Laravel\Tests\Fixtures\LookupProvider;
use Lanyard\Laravel\Tests\Fixtures\PlainUser;
use Lanyard\Laravel\Tests\Fixtures\Staff;
use Lanyard\Laravel\Tests\Fixtures\StaffUser;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;
use Mockery;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use RuntimeException;

/**
 * Who the guard's people are (LaravelSessions::isGuards()): for an Eloquent
 * provider a record of its model on its connection and table, identified by
 * its attribute, so the same class on another connection, a subclass on
 * another table or one identified otherwise is someone else, and deleting
 * one ends nobody's sessions and forgets nobody's subjects. For a provider
 * of the host's own, what it loads for the ID: the same model, or an equal
 * object.
 */
final class GuardsPeopleTest extends TestCase
{
    use SignsIn;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.connections.other', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    }

    /** @param  Application  $app */
    protected function withAProviderOfModels($app): void
    {
        $app['auth']->provider('models', fn () => new LookupProvider(fn (mixed $id) => User::query()->whereKey($id)->first()));
        $app['config']->set('auth.providers.users', ['driver' => 'models']);
    }

    /** @param  Application  $app */
    protected function withAProviderOfPlainUsers($app): void
    {
        $app['auth']->provider('plain', fn () => new LookupProvider(fn (mixed $id) => $id === '1' ? new PlainUser('1', 'users') : null));
        $app['config']->set('auth.providers.users', ['driver' => 'plain']);
    }

    /** @param  Application  $app */
    protected function onTheNullCacheStore($app): void
    {
        $app['config']->set('cache.default', 'null');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Staff::createTable();
        Schema::connection('other')->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
    }

    public function test_a_user_subclass_on_another_table_is_someone_else(): void
    {
        $ada = User::fixture('Ada');
        // Ada's ID given outright: on PostgreSQL and MySQL the users table's IDs don't restart with each test.
        $staff = StaffUser::query()->forceCreate(['id' => $ada->getKey(), 'email' => 'one@staff.test', 'password' => 'staff-password']);
        $this->assertSame($ada->getKey(), $staff->getKey());
        $this->signIn($ada);

        app(Proofs::class)->record($staff, Proof::oneTimeCode());

        $this->assertFalse(app(LaravelSessions::class)->isGuards($staff));
        $this->assertNull($this->hostSession()->proofs);
    }

    /** Dropped, but not without a word: one warning a day per user class, however many sign ins it happens at. */
    public function test_a_dropped_proof_is_logged_once(): void
    {
        $log = Log::spy();
        $ada = User::fixture('Ada');
        $staff = StaffUser::query()->forceCreate(['email' => 'one@staff.test', 'password' => 'staff-password']);
        $this->signIn($ada);

        app(Proofs::class)->record($staff, Proof::oneTimeCode());
        app(Proofs::class)->recordInsteadOfPassword($staff, Proof::oneTimeCode());
        app(Proofs::class)->passwordChecked($staff);
        app(Proofs::class)->record($ada, Proof::oneTimeCode());

        $log->shouldHaveReceived('warning')->once()->with(Mockery::on(fn (string $message) => str_starts_with($message, 'Lanyard dropped a proof (otp) for a '.StaffUser::class.": it isn't one of lanyard.guard's people")));

        $this->travel(1)->days();
        app(Proofs::class)->passwordChecked($staff);

        $log->shouldHaveReceived('warning')->twice();
    }

    /** A cache that fails costs the once-a-day, never the sign in. */
    public function test_a_dropped_proof_is_logged_when_the_cache_fails(): void
    {
        $log = Log::spy();
        $staff = StaffUser::query()->forceCreate(['email' => 'one@staff.test', 'password' => 'staff-password']);
        $this->signIn(User::fixture('Ada'));
        $this->app->instance(Cache::class, Mockery::mock(Cache::class)->shouldReceive('add')->andThrow(new RuntimeException('The cache is down.'))->getMock());

        app(Proofs::class)->record($staff, Proof::oneTimeCode());
        app(Proofs::class)->passwordChecked($staff);

        $log->shouldHaveReceived('warning')->twice()->with(Mockery::on(fn (string $message) => str_starts_with($message, 'Lanyard dropped ')));
    }

    /** The null store keeps nothing, so add() says no every time: each drop is logged rather than none. */
    #[DefineEnvironment('onTheNullCacheStore')]
    public function test_a_dropped_proof_is_logged_on_the_null_cache_store(): void
    {
        $log = Log::spy();
        $staff = StaffUser::query()->forceCreate(['email' => 'one@staff.test', 'password' => 'staff-password']);
        $this->signIn(User::fixture('Ada'));

        app(Proofs::class)->record($staff, Proof::oneTimeCode());
        app(Proofs::class)->passwordChecked($staff);

        $log->shouldHaveReceived('warning')->twice()->with(Mockery::on(fn (string $message) => str_starts_with($message, 'Lanyard dropped ')));
    }

    public function test_a_user_subclass_identified_by_another_attribute_is_someone_else(): void
    {
        $ada = User::fixture('Ada');
        $byEmail = new class extends User
        {
            public function getAuthIdentifierName(): string
            {
                return 'email';
            }
        };

        $this->assertTrue(app(LaravelSessions::class)->isGuards($ada));
        $this->assertFalse(app(LaravelSessions::class)->isGuards($byEmail->newQuery()->whereKey($ada->getKey())->firstOrFail()));
    }

    public function test_the_same_model_on_another_connection_is_someone_else(): void
    {
        $ada = User::fixture('Ada');
        $app = $this->registerApp('app');
        $this->signIn($ada);
        $signIn = $this->signInTo($app);
        $elsewhere = (new User)->setConnection('other')->newQuery()->forceCreate(['id' => $ada->getKey(), 'name' => 'Mallory', 'email' => 'mallory@other.test', 'password' => 'password']);
        $this->assertSame($ada->getKey(), $elsewhere->getKey());

        app(Proofs::class)->record($elsewhere, Proof::oneTimeCode());
        $elsewhere->delete();

        $this->assertNull($this->hostSession()->proofs);
        $this->assertLive([$signIn]);
        $this->assertTrue(DB::table('lanyard_subjects')->where('user_id', (string) $ada->getKey())->exists(), 'Their subjects stay.');

        $ada->delete();

        $this->assertEnded([$signIn]);
        $this->assertFalse(DB::table('lanyard_subjects')->where('user_id', (string) $ada->getKey())->exists());
    }

    #[DefineEnvironment('withAProviderOfModels')]
    public function test_a_provider_of_the_hosts_own_that_gives_models_is_matched_by_the_model(): void
    {
        $ada = User::fixture('Ada');
        // Ada's ID given outright: on PostgreSQL and MySQL the users table's IDs don't restart with each test.
        $elsewhere = (new User)->setConnection('other')->newQuery()->forceCreate(['id' => $ada->getKey(), 'name' => 'Mallory', 'email' => 'mallory@other.test', 'password' => 'password']);
        $sessions = app(LaravelSessions::class);

        $this->assertTrue($sessions->isGuards($ada));
        $this->assertFalse($sessions->isGuards($elsewhere));
        $this->assertFalse($sessions->isGuards(new User(['id' => $ada->getKey() + 1])), 'Nobody the provider loads.');
    }

    #[DefineEnvironment('withAProviderOfPlainUsers')]
    public function test_a_provider_of_the_hosts_own_that_gives_other_users_is_matched_by_equality(): void
    {
        $sessions = app(LaravelSessions::class);

        $this->assertTrue($sessions->isGuards(new PlainUser('1', 'users')));
        $this->assertFalse($sessions->isGuards(new PlainUser('1', 'staff')));
        $this->assertFalse($sessions->isGuards(new PlainUser('2', 'users')));
    }
}
