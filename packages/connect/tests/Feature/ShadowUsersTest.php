<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Lanyard\Connect\ConnectMisconfigured;
use Lanyard\Connect\Providers;
use Lanyard\Connect\ShadowUsers;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\Fixtures\User;
use Lanyard\Connect\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;

class ShadowUsersTest extends TestCase
{
    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    public function the_same_sub_from_two_issuers_is_two_people(): void
    {
        new FakeIdp;
        new FakeIdp('other', 'https://other.example');
        $users = app(ShadowUsers::class);

        $fromIdp = $users->for(app(Providers::class)->named('default'), 'sub-1');
        $fromOther = $users->for(app(Providers::class)->named('other'), 'sub-1');

        $this->assertNotEquals($fromIdp->getKey(), $fromOther->getKey());
        $this->assertSame($fromIdp->getKey(), $users->for(app(Providers::class)->named('default'), 'sub-1')->getKey());
    }

    #[Test]
    public function the_users_table_can_hold_the_subject_in_an_app_with_one_provider(): void
    {
        new FakeIdp;
        config(['lanyard-connect.users.subject_column' => 'sub']);

        $user = app(ShadowUsers::class)->for(app(Providers::class)->named(), 'sub-1');

        $this->assertSame('sub-1', User::sole()->sub);
        $this->assertSame($user->getKey(), app(ShadowUsers::class)->idOf(app(Providers::class)->named(), 'sub-1'));
        $this->assertSame(0, DB::table('sso_identities')->count());
    }

    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    public function the_users_table_cannot_hold_the_subject_with_two_providers(): void
    {
        new FakeIdp;
        config(['lanyard-connect.users.subject_column' => 'sub']);

        $this->expectException(ConnectMisconfigured::class);
        $this->expectExceptionMessage("'users.subject_column' keeps shadow users by sub alone");

        app(ShadowUsers::class)->for(app(Providers::class)->named(), 'sub-1');
    }

    #[Test]
    public function a_person_whose_user_the_app_deleted_starts_again_as_someone_new(): void
    {
        new FakeIdp;
        $users = app(ShadowUsers::class);
        $users->for(app(Providers::class)->named(), 'sub-1')->delete();

        $user = $users->for(app(Providers::class)->named(), 'sub-1');

        $this->assertSame([(string) $user->getKey()], DB::table('sso_identities')->pluck('user_id')->all());
    }

    #[Test]
    public function of_two_first_sign_ins_at_once_the_first_to_claim_the_subject_keeps_its_user(): void
    {
        new FakeIdp;
        $winner = User::query()->create();
        // The other sign in claimed the subject between this one's look-up and its insert.
        User::creating(function () use ($winner) {
            DB::table('sso_identities')->insertOrIgnore(['issuer' => 'https://idp.example', 'sub' => 'sub-1', 'user_id' => (string) $winner->id]);
        });

        $user = app(ShadowUsers::class)->for(app(Providers::class)->named(), 'sub-1');

        $this->assertSame($winner->id, $user->getKey());
        $this->assertSame([$winner->id], User::query()->pluck('id')->all());
    }

    #[Test]
    public function it_needs_to_know_the_user_model(): void
    {
        new FakeIdp;
        config(['auth.guards.web.provider' => null]);

        $this->expectException(ConnectMisconfigured::class);
        $this->expectExceptionMessage("Set 'users.model' in config/lanyard-connect.php");

        app(ShadowUsers::class)->for(app(Providers::class)->named(), 'sub-1');
    }
}
