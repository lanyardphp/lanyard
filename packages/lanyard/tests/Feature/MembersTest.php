<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Access;
use Lanyard\Access\Assignments;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\TestCase;

/** Who is in which group, through the governance API (Lanyard\Access\Members): people named by login, with an expiry and who added them. */
final class MembersTest extends TestCase
{
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        app(Groups::class)->create('staff', null, null);
        $this->client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback']));
        app(Assignments::class)->assignGroup($this->client, 'staff', null, null);
    }

    public function test_a_person_is_added_by_login_with_who_added_them(): void
    {
        $ada = User::fixture('Ada');
        $bob = User::fixture('Bob');

        app(Members::class)->add('staff', $ada->email, null, (string) $bob->getKey());

        $member = GroupMember::query()->sole();
        $this->assertSame([(string) $ada->getKey(), (string) $bob->getKey(), null], [$member->user_id, $member->added_by, $member->expires_at]);
        $this->assertTrue(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));
    }

    public function test_a_member_with_an_expiry_is_in_the_group_until_that_moment(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');

        app(Members::class)->add('staff', $ada->email, '+1 hour', null);

        $this->travel(3599)->seconds();
        $this->assertTrue(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));

        $this->travel(1)->second();
        $this->assertFalse(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));
    }

    public function test_adding_an_expired_member_again_gives_them_the_new_expiry_and_who_added_them(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        $bob = User::fixture('Bob');
        app(Members::class)->add('staff', $ada->email, '+1 hour', null);
        $this->travel(2)->hours();
        GroupMember::query()->update(['ended_at' => now()]);
        $added = GroupMember::query()->sole();

        app(Members::class)->add('staff', $ada->email, '+1 day', (string) $bob->getKey());

        $member = GroupMember::query()->sole();
        $this->assertSame($added->id, $member->id);
        $this->assertEquals(now()->addDay(), $member->expires_at);
        $this->assertNull($member->ended_at);
        $this->assertSame((string) $bob->getKey(), $member->added_by);
        $this->assertEquals($added->created_at, $member->created_at);
        $this->assertTrue(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));
    }

    public function test_adding_a_member_again_without_an_expiry_keeps_them_in_for_good(): void
    {
        $ada = User::fixture('Ada');
        app(Members::class)->add('staff', $ada->email, '+1 hour', null);

        app(Members::class)->add('staff', $ada->email, null, null);

        $this->assertNull(GroupMember::query()->sole()->expires_at);
    }

    public function test_a_member_is_removed_once(): void
    {
        $ada = User::fixture('Ada');
        app(Members::class)->add('staff', $ada->email, null, null);

        $this->assertTrue(app(Members::class)->remove('staff', $ada->email, null));
        $this->assertFalse(app(Members::class)->remove('staff', $ada->email, null));

        $this->assertSame(0, GroupMember::query()->count());
        $this->assertFalse(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));
    }

    public function test_a_members_expiry_is_set_with_who_set_it_and_who_added_them_kept(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        $bob = (string) User::fixture('Bob')->getKey();
        $cy = (string) User::fixture('Cy')->getKey();
        app(Members::class)->add('staff', $ada->email, '+1 hour', $bob);

        $this->assertTrue(app(Members::class)->setExpiry('staff', $ada->email, '+1 day', $cy));

        $member = GroupMember::query()->sole();
        $this->assertEquals(now()->addDay(), $member->expires_at);
        $this->assertSame($bob, $member->added_by);
        $row = DB::table('lanyard_audit_events')->orderByDesc('id')->first();
        $this->assertSame(['member_expiry_set', $cy, (string) $ada->getKey(), $member->group_id], [$row?->action, $row?->actor_id, $row?->user_id, (int) $row?->group_id]);
        $this->assertSame(['group' => 'staff', 'expires_at' => now()->addDay()->toIso8601ZuluString()], json_decode((string) $row?->details, true));
        $this->travel(2)->hours();
        $this->assertTrue(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));

        app(Members::class)->setExpiry('staff', $ada->email, null, $cy);

        $this->assertNull(GroupMember::query()->sole()->expires_at);
    }

    public function test_only_a_membership_the_sweep_hasnt_ended_gets_a_new_expiry(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        $bob = User::fixture('Bob');
        app(Members::class)->add('staff', $ada->email, '+1 hour', null);
        $this->travel(2)->hours();
        GroupMember::query()->update(['ended_at' => now()]);

        $this->assertFalse(app(Members::class)->setExpiry('staff', $ada->email, '+1 day', null));
        $this->assertFalse(app(Members::class)->setExpiry('staff', $bob->email, '+1 day', null));

        $this->assertEquals(now()->subHour(), GroupMember::query()->sole()->expires_at);
        $this->assertFalse(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));
        $this->assertSame(0, DB::table('lanyard_audit_events')->where('action', 'member_expiry_set')->count());
    }

    public function test_an_expiry_that_isnt_in_the_future_changes_no_membership(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        app(Members::class)->add('staff', $ada->email, '+1 hour', null);

        $this->assertRefused('expires', 'The expiry (expires) has to be in the future, and '.now()->subMinute()->toIso8601ZuluString().' isn\'t.', fn (Members $members) => $members->setExpiry('staff', $ada->email, '-1 minute', null));
        $this->assertEquals(now()->addHour(), GroupMember::query()->sole()->expires_at);
    }

    public function test_nobody_signing_in_with_the_login_is_refused_by_its_name(): void
    {
        $this->assertRefused('person', 'Nobody signs in as "nobody@example.test" (person).', fn (Members $members) => $members->add('staff', 'nobody@example.test', null, null));
        $this->assertRefused('person', 'Nobody signs in as "nobody@example.test" (person).', fn (Members $members) => $members->remove('staff', 'nobody@example.test', null));
        $this->assertRefused('person', 'Nobody signs in as "nobody@example.test" (person).', fn (Members $members) => $members->setExpiry('staff', 'nobody@example.test', null, null));
    }

    public function test_a_group_that_doesnt_exist_is_refused_by_its_name(): void
    {
        $ada = User::fixture('Ada');

        $this->assertRefused('group', 'There is no group "other" (group).', fn (Members $members) => $members->add('other', $ada->email, null, null));
        $this->assertRefused('group', 'There is no group "other" (group).', fn (Members $members) => $members->remove('other', $ada->email, null));
    }

    public function test_an_expiry_that_isnt_a_time_in_the_future_adds_nobody(): void
    {
        $ada = User::fixture('Ada');

        $this->assertRefused('expires', 'The expiry (expires) "soon" isn\'t a time: give a moment, such as "2026-12-01T09:00:00Z", or a time from now, such as "+1 hour".', fn (Members $members) => $members->add('staff', $ada->email, 'soon', null));
        $this->assertSame(0, GroupMember::query()->count());
    }

    /** @param  callable(Members): mixed  $operation */
    private function assertRefused(string $argument, string $message, callable $operation): void
    {
        try {
            $operation(app(Members::class));
            $this->fail('Not refused.');
        } catch (ValidationException $refusal) {
            $this->assertSame([$argument => [$message]], $refusal->errors());
        }
    }
}
