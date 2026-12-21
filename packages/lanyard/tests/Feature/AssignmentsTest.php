<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Access;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\Group;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Subjects\Subjects;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\TestCase;

/**
 * Who may use a client, through the governance API (Lanyard\Access\
 * Assignments): everyone or those assigned, groups and people assigned and
 * unassigned, and the group list replaced, saying who loses access.
 */
final class AssignmentsTest extends TestCase
{
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback']));
        app(Groups::class)->create('staff', null, null);
        app(Groups::class)->create('ops', null, null);
        app(Groups::class)->create('sales', null, null);
    }

    public function test_opening_a_client_to_everyone_takes_nobodys_access_and_closing_it_again_says_whose_it_took(): void
    {
        $ada = $this->signedIn('Ada');
        $bob = $this->signedIn('Bob');
        $this->signedIn('Cy');
        app(Assignments::class)->assignPerson($this->client, $ada->email, null, null);

        $this->assertSame([], app(Assignments::class)->setAccess($this->client, ClientAccess::Everyone, null));
        $this->assertSame(ClientAccess::Everyone, $this->client->refresh()->access);
        $this->assertTrue(app(Access::class)->mayUse((string) $bob->getKey(), $this->client));

        $lost = app(Assignments::class)->setAccess($this->client, ClientAccess::Assigned, null);

        $this->assertEqualsCanonicalizing([(string) $bob->getKey(), $this->idOf('Cy')], $lost);
        $this->assertSame(ClientAccess::Assigned, $this->client->refresh()->access);
        $this->assertTrue(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));
    }

    public function test_a_group_is_assigned_and_unassigned_once(): void
    {
        $ada = User::fixture('Ada');
        app(Members::class)->add('staff', $ada->email, null, null);

        app(Assignments::class)->assignGroup($this->client, 'staff', null, null);
        $this->assertTrue(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));

        $this->assertTrue(app(Assignments::class)->unassignGroup($this->client, 'staff', null));
        $this->assertFalse(app(Assignments::class)->unassignGroup($this->client, 'staff', null));
        $this->assertFalse(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));
        $this->assertSame(0, ClientAssignment::query()->count());
    }

    public function test_a_person_is_assigned_and_unassigned_once(): void
    {
        $ada = User::fixture('Ada');

        app(Assignments::class)->assignPerson($this->client, $ada->email, null, null);
        $this->assertTrue(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));

        $this->assertTrue(app(Assignments::class)->unassignPerson($this->client, $ada->email, null));
        $this->assertFalse(app(Assignments::class)->unassignPerson($this->client, $ada->email, null));
        $this->assertFalse(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));
    }

    public function test_an_assignment_with_an_expiry_lasts_until_that_moment(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        $bob = User::fixture('Bob');
        app(Members::class)->add('staff', $bob->email, null, null);

        app(Assignments::class)->assignPerson($this->client, $ada->email, '+1 hour', null);
        app(Assignments::class)->assignGroup($this->client, 'staff', now()->addHour(), null);

        $this->travel(3599)->seconds();
        $this->assertTrue(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));
        $this->assertTrue(app(Access::class)->mayUse((string) $bob->getKey(), $this->client));

        $this->travel(1)->second();
        $this->assertFalse(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));
        $this->assertFalse(app(Access::class)->mayUse((string) $bob->getKey(), $this->client));
    }

    public function test_assigning_an_expired_assignment_again_gives_it_the_new_expiry(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        app(Assignments::class)->assignPerson($this->client, $ada->email, '+1 hour', null);
        app(Assignments::class)->assignGroup($this->client, 'staff', '+1 hour', null);
        $this->travel(2)->hours();
        ClientAssignment::query()->update(['ended_at' => now()]);
        $assigned = ClientAssignment::query()->orderBy('id')->pluck('id')->all();

        app(Assignments::class)->assignPerson($this->client, $ada->email, '+1 day', null);
        app(Assignments::class)->assignGroup($this->client, 'staff', null, null);

        $this->assertSame($assigned, ClientAssignment::query()->orderBy('id')->pluck('id')->all());
        $this->assertEquals(now()->addDay(), ClientAssignment::query()->where('user_id', (string) $ada->getKey())->sole()->expires_at);
        $this->assertNull(ClientAssignment::query()->whereNotNull('group_id')->sole()->expires_at);
        $this->assertSame(0, ClientAssignment::query()->whereNotNull('ended_at')->count());
        $this->assertTrue(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));
    }

    public function test_replacing_the_groups_keeps_the_people_assigned_and_the_groups_that_stay_and_says_who_loses_access(): void
    {
        $this->freezeSecond();
        $this->client->forceFill(['access' => ClientAccess::Everyone])->save();
        $staffer = $this->signedIn('Staffer');
        $opsPerson = $this->signedIn('Ops');
        $salesPerson = $this->signedIn('Sales');
        $assigned = $this->signedIn('Assigned');
        $both = $this->signedIn('Both');
        $this->signedIn('Nobody');
        app(Members::class)->add('staff', $staffer->email, null, null);
        app(Members::class)->add('ops', $opsPerson->email, null, null);
        app(Members::class)->add('sales', $salesPerson->email, null, null);
        app(Members::class)->add('sales', $both->email, null, null);
        app(Members::class)->add('ops', $both->email, null, null);
        app(Assignments::class)->assignPerson($this->client, $assigned->email, null, null);
        app(Assignments::class)->assignGroup($this->client, 'staff', '+1 day', null);
        app(Assignments::class)->assignGroup($this->client, 'sales', null, null);
        $staffRow = ClientAssignment::query()->where('group_id', $this->groupId('staff'))->sole();

        $lost = app(Assignments::class)->replaceGroups($this->client, ['staff', 'ops', 'ops'], null);

        $this->assertEqualsCanonicalizing([$this->idOf('Sales'), $this->idOf('Nobody')], $lost);
        $this->assertSame(ClientAccess::Assigned, $this->client->refresh()->access);
        $this->assertEqualsCanonicalizing([$this->groupId('staff'), $this->groupId('ops')], ClientAssignment::query()->whereNotNull('group_id')->pluck('group_id')->all());
        $this->assertTrue($staffRow->is(ClientAssignment::query()->where('group_id', $this->groupId('staff'))->sole()));
        $this->assertEquals(now()->addDay(), $staffRow->refresh()->expires_at);
        $this->assertSame((string) $assigned->getKey(), ClientAssignment::query()->whereNotNull('user_id')->sole()->user_id);
        foreach ([$staffer, $opsPerson, $assigned, $both] as $person) {
            $this->assertTrue(app(Access::class)->mayUse((string) $person->getKey(), $this->client));
        }
    }

    public function test_replacing_the_groups_with_ones_that_dont_exist_changes_nothing(): void
    {
        app(Assignments::class)->assignGroup($this->client, 'staff', null, null);

        $this->assertRefused('groups', ['There is no group "devs" (groups).', 'There is no group "qa" (groups).'], fn (Assignments $assignments) => $assignments->replaceGroups($this->client, ['ops', 'devs', 'qa'], null));

        $this->assertSame([$this->groupId('staff')], ClientAssignment::query()->pluck('group_id')->all());
    }

    public function test_a_group_or_person_that_doesnt_exist_is_refused_by_its_name(): void
    {
        $this->assertRefused('group', ['There is no group "devs" (group).'], fn (Assignments $assignments) => $assignments->assignGroup($this->client, 'devs', null, null));
        $this->assertRefused('group', ['There is no group "devs" (group).'], fn (Assignments $assignments) => $assignments->unassignGroup($this->client, 'devs', null));
        $this->assertRefused('person', ['Nobody signs in as "nobody@example.test" (person).'], fn (Assignments $assignments) => $assignments->assignPerson($this->client, 'nobody@example.test', null, null));
        $this->assertRefused('person', ['Nobody signs in as "nobody@example.test" (person).'], fn (Assignments $assignments) => $assignments->unassignPerson($this->client, 'nobody@example.test', null));
        $this->assertRefused('person', ['Nobody signs in as "nobody@example.test" (person).'], fn (Assignments $assignments) => $assignments->setPersonExpiry($this->client, 'nobody@example.test', null, null));
        $this->assertSame(0, ClientAssignment::query()->count());
    }

    public function test_a_persons_assignment_gets_a_new_expiry_with_who_set_it_and_its_approval_kept(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        $op = (string) User::fixture('Op')->getKey();
        app(Assignments::class)->assignApproved($this->client, (string) $ada->getKey(), now()->addHour()->toImmutable(), $op);

        $this->assertTrue(app(Assignments::class)->setPersonExpiry($this->client, $ada->email, '+1 day', $op));

        $assignment = ClientAssignment::query()->sole();
        $this->assertEquals(now()->addDay(), $assignment->expires_at);
        $this->assertSame([(string) $ada->getKey(), $op], [$assignment->requested_by, $assignment->approved_by]);
        $row = DB::table('lanyard_audit_events')->orderByDesc('id')->first();
        $this->assertSame(['assignment_expiry_set', $op, (string) $ada->getKey(), $this->client->id], [$row?->action, $row?->actor_id, $row?->user_id, $row?->client_id]);
        $this->assertSame(['expires_at' => now()->addDay()->toIso8601ZuluString()], json_decode((string) $row?->details, true));
        $this->travel(2)->hours();
        $this->assertTrue(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));

        app(Assignments::class)->setPersonExpiry($this->client, $ada->email, null, null);

        $this->assertNull(ClientAssignment::query()->sole()->expires_at);
    }

    public function test_only_a_persons_own_assignment_the_sweep_hasnt_ended_gets_a_new_expiry(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        $bob = User::fixture('Bob');
        app(Members::class)->add('staff', $bob->email, null, null);
        app(Assignments::class)->assignGroup($this->client, 'staff', '+1 hour', null);
        app(Assignments::class)->assignPerson($this->client, $ada->email, '+1 hour', null);
        $this->travel(2)->hours();
        ClientAssignment::query()->whereNotNull('user_id')->update(['ended_at' => now()]);

        $this->assertFalse(app(Assignments::class)->setPersonExpiry($this->client, $ada->email, '+1 day', null));
        $this->assertFalse(app(Assignments::class)->setPersonExpiry($this->client, $bob->email, '+1 day', null));

        $this->assertEquals([now()->subHour(), now()->subHour()], ClientAssignment::query()->orderBy('id')->pluck('expires_at')->all());
        $this->assertFalse(app(Access::class)->mayUse((string) $ada->getKey(), $this->client));
        $this->assertSame(0, DB::table('lanyard_audit_events')->where('action', 'assignment_expiry_set')->count());
    }

    public function test_an_expiry_in_the_past_changes_no_assignment(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        app(Assignments::class)->assignPerson($this->client, $ada->email, '+1 hour', null);

        $this->assertRefused('expires', ['The expiry (expires) has to be in the future, and '.now()->subMinute()->toIso8601ZuluString().' isn\'t.'], fn (Assignments $assignments) => $assignments->setPersonExpiry($this->client, $ada->email, '-1 minute', null));
        $this->assertEquals(now()->addHour(), ClientAssignment::query()->sole()->expires_at);
    }

    public function test_an_expiry_in_the_past_assigns_nobody(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        $message = 'The expiry (expires) has to be in the future, and '.now()->subMinute()->toIso8601ZuluString().' isn\'t.';

        $this->assertRefused('expires', [$message], fn (Assignments $assignments) => $assignments->assignPerson($this->client, $ada->email, '-1 minute', null));
        $this->assertRefused('expires', [$message], fn (Assignments $assignments) => $assignments->assignGroup($this->client, 'staff', now()->subMinute(), null));
        $this->assertSame(0, ClientAssignment::query()->count());
    }

    /** Someone signed in to the client, which a removal can only take access from. */
    private function signedIn(string $name): User
    {
        $person = User::fixture($name);
        app(Subjects::class)->grant($this->client, $person);

        return $person;
    }

    private function idOf(string $name): string
    {
        return (string) User::query()->where('name', $name)->sole()->getKey();
    }

    private function groupId(string $name): int
    {
        return Group::query()->where('name', $name)->sole()->id;
    }

    /**
     * @param  list<string>  $messages
     * @param  callable(Assignments): mixed  $operation
     */
    private function assertRefused(string $argument, array $messages, callable $operation): void
    {
        try {
            $operation(app(Assignments::class));
            $this->fail('Not refused.');
        } catch (ValidationException $refusal) {
            $this->assertSame([$argument => $messages], $refusal->errors());
        }
    }
}
