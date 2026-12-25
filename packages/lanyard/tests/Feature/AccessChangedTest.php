<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Events\AccessChanged;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\Group;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\TestCase;
use RuntimeException;

/** Each change through the governance API says so (AccessChanged), once committed, by ID and string only, with who made it. */
final class AccessChangedTest extends TestCase
{
    public function test_each_change_says_what_it_was_about_and_who_made_it_in_ids_and_strings(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        $operator = (string) User::fixture('Op')->getKey();
        $adaId = (string) $ada->getKey();
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback']));
        $inAnHour = now()->addHour()->toIso8601ZuluString();
        Event::fake([AccessChanged::class]);

        app(Groups::class)->create('staff', 'Staff', $operator);
        app(Groups::class)->create('ops', null, null);
        $staff = Group::query()->where('name', 'staff')->sole()->id;
        $ops = Group::query()->where('name', 'ops')->sole()->id;
        app(Groups::class)->rename('staff', 'All staff', $operator);
        app(Members::class)->add('staff', $ada->email, '+1 hour', $operator);
        app(Members::class)->remove('staff', $ada->email, $operator);
        app(Assignments::class)->setAccess($client, ClientAccess::Everyone, $operator);
        app(Assignments::class)->assignGroup($client, 'staff', '+1 hour', $operator);
        app(Assignments::class)->assignPerson($client, $ada->email, null, $operator);
        app(Assignments::class)->replaceGroups($client, ['ops'], $operator);
        app(Assignments::class)->unassignPerson($client, $ada->email, $operator);
        app(Assignments::class)->unassignGroup($client, 'ops', $operator);
        app(Groups::class)->delete('ops', $operator);

        $this->assertEquals([
            new AccessChanged(AccessChanged::GROUP_CREATED, null, $operator, ['group_id' => $staff, 'group' => 'staff', 'display_name' => 'Staff']),
            new AccessChanged(AccessChanged::GROUP_CREATED, null, null, ['group_id' => $ops, 'group' => 'ops', 'display_name' => 'ops']),
            new AccessChanged(AccessChanged::GROUP_RENAMED, null, $operator, ['group_id' => $staff, 'group' => 'staff', 'display_name' => 'All staff']),
            new AccessChanged(AccessChanged::MEMBER_ADDED, $adaId, $operator, ['group_id' => $staff, 'group' => 'staff', 'expires_at' => $inAnHour]),
            new AccessChanged(AccessChanged::MEMBER_REMOVED, $adaId, $operator, ['group_id' => $staff, 'group' => 'staff']),
            new AccessChanged(AccessChanged::CLIENT_ACCESS_SET, null, $operator, ['client_id' => $client->id, 'access' => 'everyone']),
            new AccessChanged(AccessChanged::ASSIGNED, null, $operator, ['client_id' => $client->id, 'group_id' => $staff, 'group' => 'staff', 'expires_at' => $inAnHour]),
            new AccessChanged(AccessChanged::ASSIGNED, $adaId, $operator, ['client_id' => $client->id, 'expires_at' => null]),
            new AccessChanged(AccessChanged::CLIENT_ACCESS_SET, null, $operator, ['client_id' => $client->id, 'access' => 'assigned']),
            new AccessChanged(AccessChanged::ASSIGNED, null, $operator, ['client_id' => $client->id, 'group_id' => $ops, 'group' => 'ops', 'expires_at' => null]),
            new AccessChanged(AccessChanged::UNASSIGNED, null, $operator, ['client_id' => $client->id, 'group_id' => $staff, 'group' => 'staff']),
            new AccessChanged(AccessChanged::UNASSIGNED, $adaId, $operator, ['client_id' => $client->id]),
            new AccessChanged(AccessChanged::UNASSIGNED, null, $operator, ['client_id' => $client->id, 'group_id' => $ops, 'group' => 'ops']),
            new AccessChanged(AccessChanged::GROUP_DELETED, null, $operator, ['group_id' => $ops, 'group' => 'ops', 'display_name' => 'ops']),
        ], $events = Event::dispatched(AccessChanged::class)->flatten()->all());

        foreach ($events as $event) {
            foreach ([...array_diff_key(get_object_vars($event), ['details' => true]), ...$event->details] as $name => $value) {
                $this->assertTrue(is_string($value) || is_int($value) || $value === null, "{$event->change}'s {$name} is a string, an ID or nothing");
            }
        }
    }

    public function test_a_removal_by_id_adds_its_details_to_the_groups_or_clients_own_and_never_replaces_them(): void
    {
        $ada = User::fixture('Ada');
        $adaId = (string) $ada->getKey();
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback']));
        $other = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'other', redirectUris: ['https://other.example/callback']));
        app(Groups::class)->create('staff', null, null);
        app(Groups::class)->create('ops', null, null);
        $staff = Group::query()->where('name', 'staff')->sole();
        $ops = Group::query()->where('name', 'ops')->sole()->id;
        app(Members::class)->add('staff', $ada->email, null, null);
        app(Assignments::class)->assignPerson($client, $ada->email, null, null);
        Event::fake([AccessChanged::class]);

        app(Members::class)->removeById($staff, $adaId, null, ['group_id' => $ops, 'group' => 'ops', 'review_id' => 7]);
        app(Assignments::class)->unassignPersonById($client, $adaId, null, ['client_id' => $other->id, 'review_id' => 7]);

        $this->assertEquals([
            new AccessChanged(AccessChanged::MEMBER_REMOVED, $adaId, null, ['group_id' => $staff->id, 'group' => 'staff', 'review_id' => 7]),
            new AccessChanged(AccessChanged::UNASSIGNED, $adaId, null, ['client_id' => $client->id, 'review_id' => 7]),
        ], Event::dispatched(AccessChanged::class)->flatten()->all());
    }

    public function test_a_change_that_changes_nothing_says_nothing(): void
    {
        $ada = User::fixture('Ada');
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback']));
        app(Groups::class)->create('staff', 'Staff', null);
        Event::fake([AccessChanged::class]);

        app(Groups::class)->create('staff', null, null);
        app(Groups::class)->rename('staff', 'Staff', null);
        app(Members::class)->remove('staff', $ada->email, null);
        app(Assignments::class)->setAccess($client, ClientAccess::Assigned, null);
        app(Assignments::class)->unassignGroup($client, 'staff', null);
        app(Assignments::class)->unassignPerson($client, $ada->email, null);

        Event::assertNotDispatched(AccessChanged::class);
    }

    public function test_asking_to_use_a_client_and_each_decision_say_so_by_id_and_never_with_the_reason(): void
    {
        $this->freezeSecond();
        $adaId = (string) User::fixture('Ada')->getKey();
        $approver = (string) User::fixture('Op')->getKey();
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback']));
        Event::fake([AccessChanged::class]);

        app(AccessRequests::class)->setRequestable($client, true, $approver);
        $denied = app(AccessRequests::class)->request($adaId, $client->id, 'a reason that stays in the table');
        app(AccessRequests::class)->request($adaId, $client->id, null);
        app(AccessRequests::class)->deny($denied->id, $approver, 'a decision that stays in the table');
        $approved = app(AccessRequests::class)->request($adaId, $client->id, 'a reason that stays in the table');
        app(AccessRequests::class)->approve($approved->id, $approver, '+1 hour');
        app(AccessRequests::class)->setRequestable($client, true, null);
        app(AccessRequests::class)->setRequestable($client, false, null);

        $this->assertEquals([
            new AccessChanged(AccessChanged::CLIENT_REQUESTABLE_SET, null, $approver, ['client_id' => $client->id, 'requestable' => 'yes']),
            new AccessChanged(AccessChanged::REQUESTED, $adaId, $adaId, ['request_id' => $denied->id, 'client_id' => $client->id]),
            new AccessChanged(AccessChanged::REQUEST_DENIED, $adaId, $approver, ['request_id' => $denied->id, 'client_id' => $client->id]),
            new AccessChanged(AccessChanged::REQUESTED, $adaId, $adaId, ['request_id' => $approved->id, 'client_id' => $client->id]),
            new AccessChanged(AccessChanged::REQUEST_APPROVED, $adaId, $approver, ['request_id' => $approved->id, 'client_id' => $client->id, 'expires_at' => now()->addHour()->toIso8601ZuluString()]),
            new AccessChanged(AccessChanged::ASSIGNED, $adaId, $approver, ['client_id' => $client->id, 'expires_at' => now()->addHour()->toIso8601ZuluString()]),
            new AccessChanged(AccessChanged::CLIENT_REQUESTABLE_SET, null, null, ['client_id' => $client->id, 'requestable' => 'no']),
        ], $events = Event::dispatched(AccessChanged::class)->flatten()->all());
        $this->assertStringNotContainsString('stays in the table', serialize($events));
    }

    public function test_a_refused_request_or_decision_says_nothing(): void
    {
        $adaId = (string) User::fixture('Ada')->getKey();
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback']));
        app(AccessRequests::class)->setRequestable($client, true, null);
        $request = app(AccessRequests::class)->request($adaId, $client->id, null);
        Event::fake([AccessChanged::class]);

        foreach ([
            fn () => app(AccessRequests::class)->request($adaId, 'no-such-client', null),
            fn () => app(AccessRequests::class)->approve($request->id, $adaId, null),
            fn () => app(AccessRequests::class)->deny($request->id, null, null),
            fn () => app(AccessRequests::class)->approve($request->id, (string) User::fixture('Op')->getKey(), 'yesterday'),
        ] as $refused) {
            try {
                $refused();
                $this->fail('It was not refused.');
            } catch (ValidationException) {
            }
        }

        Event::assertNotDispatched(AccessChanged::class);
    }

    public function test_setting_a_minimum_level_says_so_and_setting_the_same_one_says_nothing(): void
    {
        $operator = (string) User::fixture('Op')->getKey();
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback']));
        $staff = app(Groups::class)->create('staff', null, null)->id;
        Event::fake([AccessChanged::class]);

        app(Clients::class)->setMinimumAcr($client, 'high', $operator);
        app(Clients::class)->setMinimumAcr($client, 'high', $operator);
        app(Clients::class)->setMinimumAcr($client, null, null);
        app(Groups::class)->setMinimumAcr('staff', 'high', $operator);
        app(Groups::class)->setMinimumAcr('staff', 'high', $operator);
        app(Groups::class)->setMinimumAcr('staff', null, null);

        $this->assertEquals([
            new AccessChanged(AccessChanged::CLIENT_MINIMUM_SET, null, $operator, ['client_id' => $client->id, 'min_acr' => 'high']),
            new AccessChanged(AccessChanged::CLIENT_MINIMUM_SET, null, null, ['client_id' => $client->id, 'min_acr' => null]),
            new AccessChanged(AccessChanged::GROUP_MINIMUM_SET, null, $operator, ['group_id' => $staff, 'group' => 'staff', 'min_acr' => 'high']),
            new AccessChanged(AccessChanged::GROUP_MINIMUM_SET, null, null, ['group_id' => $staff, 'group' => 'staff', 'min_acr' => null]),
        ], Event::dispatched(AccessChanged::class)->flatten()->all());
    }

    /**
     * Registering a client again changes the settings it gives through the
     * calls that change each on its own, so each says so; a new client's
     * are where it starts, and say nothing.
     */
    public function test_registering_a_client_again_says_each_setting_it_changes_as_its_own_call_does(): void
    {
        $register = fn (?string $id, mixed ...$settings) => app(Clients::class)->register(
            app(ClientRegistrations::class)->make(...['name' => 'app', 'redirectUris' => ['https://app.example/callback'], 'id' => $id, ...$settings]),
        );
        Event::fake([AccessChanged::class]);

        $client = $register(null, access: ClientAccess::Everyone, requestable: true, minAcr: 'high', claimMap: ['work_email' => 'email']);
        $this->assertSame([], Event::dispatched(AccessChanged::class)->all());

        $register($client->id, access: ClientAccess::Assigned, requestable: false, minAcr: 'low', claimMap: ['team_email' => 'email']);

        // Their order isn't the point: access changes in a transaction of its own inside the registration's.
        $this->assertEqualsCanonicalizing([
            new AccessChanged(AccessChanged::CLIENT_REQUESTABLE_SET, null, null, ['client_id' => $client->id, 'requestable' => 'no']),
            new AccessChanged(AccessChanged::CLIENT_MINIMUM_SET, null, null, ['client_id' => $client->id, 'min_acr' => 'low']),
            new AccessChanged(AccessChanged::CLIENT_CLAIM_MAPPED, null, null, ['client_id' => $client->id, 'claim' => 'work_email', 'path' => null]),
            new AccessChanged(AccessChanged::CLIENT_CLAIM_MAPPED, null, null, ['client_id' => $client->id, 'claim' => 'team_email', 'path' => 'email']),
            new AccessChanged(AccessChanged::CLIENT_ACCESS_SET, null, null, ['client_id' => $client->id, 'access' => 'assigned']),
        ], Event::dispatched(AccessChanged::class)->flatten()->all());
        $this->assertSame(['team_email' => 'email'], $client->refresh()->claim_map);
    }

    public function test_a_change_says_so_once_committed_and_never_when_rolled_back(): void
    {
        Event::fake([AccessChanged::class]);

        DB::transaction(function () {
            app(Groups::class)->create('staff', null, null);
            Event::assertNotDispatched(AccessChanged::class);
        });
        Event::assertDispatchedTimes(AccessChanged::class, 1);

        try {
            DB::transaction(function () {
                app(Groups::class)->create('ops', null, null);
                app(Groups::class)->delete('staff', null);

                throw new RuntimeException('The caller changed its mind.');
            });
        } catch (RuntimeException) {
        }

        Event::assertDispatchedTimes(AccessChanged::class, 1);
        $this->assertSame(['staff'], Group::query()->pluck('name')->all());
    }
}
