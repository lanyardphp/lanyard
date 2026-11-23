<?php

namespace Lanyard\Tests\Feature;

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

    public function test_nobody_signing_in_with_the_login_is_refused_by_its_name(): void
    {
        $this->assertRefused('person', 'Nobody signs in as "nobody@example.test" (person).', fn (Members $members) => $members->add('staff', 'nobody@example.test', null, null));
        $this->assertRefused('person', 'Nobody signs in as "nobody@example.test" (person).', fn (Members $members) => $members->remove('staff', 'nobody@example.test', null));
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
