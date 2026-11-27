<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lanyard\Contracts\People;
use Lanyard\Contracts\SignInGate;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\Fixtures\UserByUuid;
use Lanyard\Tests\TestCase;

/** The host's people through its user provider: findMany() finds whom find() finds. */
final class PeopleTest extends TestCase
{
    public function test_with_no_adapter_that_knows_who_is_turned_away_everyone_may_sign_in(): void
    {
        $this->assertTrue(app(SignInGate::class)->allowsSignIn(User::fixture('Ada')));
    }

    public function test_people_are_found_by_the_auth_identifier_even_when_it_isnt_the_primary_key(): void
    {
        config(['auth.providers.users.model' => UserByUuid::class]);
        Schema::table('users', fn (Blueprint $table) => $table->string('uuid')->nullable());
        User::fixture('Ada');
        $bob = UserByUuid::fixture('Bob');
        $bob->forceFill(['uuid' => '1'.Str::uuid()])->save();
        $id = (string) $bob->getAuthIdentifier();

        $people = app(People::class);

        $this->assertSame($id, $people->find($id)?->getAuthIdentifier());
        $this->assertSame([$id], array_keys($people->findMany([$id])));
    }

    public function test_a_query_the_provider_narrows_people_by_applies_to_both(): void
    {
        Auth::provider('verified', fn (Application $app) => (new EloquentUserProvider($app->make('hash'), User::class))
            ->withQuery(fn (Builder $query) => $query->whereNotNull('email_verified_at')));
        config(['auth.providers.users.driver' => 'verified']);
        $ada = User::fixture('Ada');
        $bob = User::fixture('Bob');
        $bob->forceFill(['email_verified_at' => null])->save();

        $people = app(People::class);

        $this->assertNull($people->find((string) $bob->id));
        $this->assertSame([(int) $ada->id], array_keys($people->findMany([(string) $ada->id, (string) $bob->id])));
    }
}
