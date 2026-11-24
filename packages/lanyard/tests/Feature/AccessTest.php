<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Lanyard\Access\Access;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Models\AccessRequest;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Subjects\Subjects;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who may use which client now (Lanyard\Access\Access), asked each of its
 * three ways: may this person use it, which clients may they use, and which
 * of the people signed in to it may use it. Nothing enforces it yet.
 */
final class AccessTest extends TestCase
{
    /** @var list<User> */
    private array $people = [];

    public function test_a_client_open_to_everyone_is_anyones_to_use(): void
    {
        $client = $this->client('app', ClientAccess::Everyone);
        $ada = $this->person('Ada');

        $this->assertWhoMayUse($client, $ada);
    }

    public function test_a_new_client_admits_nobody_until_someone_is_assigned_to_it(): void
    {
        $client = $this->client('app');
        $this->person('Ada');

        $this->assertSame(ClientAccess::Assigned, $client->access);
        $this->assertWhoMayUse($client);
    }

    public function test_an_assignment_to_a_person_gives_them_access_and_nobody_else(): void
    {
        $client = $this->client('app');
        $ada = $this->person('Ada');
        $this->person('Bob');

        $this->assign($client, $ada);

        $this->assertWhoMayUse($client, $ada);
    }

    public function test_a_groups_assignment_gives_its_members_access_and_nobody_else(): void
    {
        $client = $this->client('app');
        $ada = $this->person('Ada');
        $bob = $this->person('Bob');
        $staff = $this->group('staff');
        $this->addMember($staff, $ada);
        $this->addMember($this->group('other'), $bob);

        $this->assign($client, $staff);

        $this->assertWhoMayUse($client, $ada);
    }

    public function test_with_two_paths_to_a_client_losing_one_keeps_access(): void
    {
        $client = $this->client('app');
        $ada = $this->person('Ada');
        $staff = $this->group('staff');
        $this->addMember($staff, $ada);
        $toTheGroup = $this->assign($client, $staff);
        $toAda = $this->assign($client, $ada);

        $this->assertWhoMayUse($client, $ada);

        $toAda->delete();
        $this->assertWhoMayUse($client, $ada);

        $toTheGroup->delete();
        $this->assertWhoMayUse($client);
    }

    /** @param  'assignment to the person'|'membership'|'assignment to the group'  $expiring */
    #[DataProvider('expiringPaths')]
    public function test_access_ends_at_the_moment_its_path_expires(string $expiring): void
    {
        $this->freezeSecond();
        $client = $this->client('app');
        $ada = $this->person('Ada');
        $staff = $this->group('staff');
        $expiresAt = now()->addHour();

        match ($expiring) {
            'assignment to the person' => $this->assign($client, $ada, $expiresAt),
            'membership' => [$this->addMember($staff, $ada, $expiresAt), $this->assign($client, $staff)],
            'assignment to the group' => [$this->addMember($staff, $ada), $this->assign($client, $staff, $expiresAt)],
        };

        $this->travel(3599)->seconds();
        $this->assertWhoMayUse($client, $ada);

        $this->travel(1)->second();
        $this->assertWhoMayUse($client);
    }

    /** @return array<string, array{'assignment to the person'|'membership'|'assignment to the group'}> */
    public static function expiringPaths(): array
    {
        return [
            'the assignment to the person' => ['assignment to the person'],
            'the membership' => ['membership'],
            'the assignment to the group' => ['assignment to the group'],
        ];
    }

    /**
     * The sweep signed the person out when it ended the row, so the row
     * gives nothing again, even with an expiry still to come (a wall clock
     * that went back, a write that skipped the renewal), until it's renewed.
     *
     * @param  'assignment to the person'|'membership'|'assignment to the group'  $ended
     */
    #[DataProvider('expiringPaths')]
    public function test_a_path_the_sweep_ended_gives_no_access_until_it_is_renewed(string $ended): void
    {
        $client = $this->client('app');
        $ada = $this->person('Ada');
        $staff = $this->group('staff');
        $row = match ($ended) {
            'assignment to the person' => $this->assign($client, $ada, now()->addHour()),
            'membership' => [$this->addMember($staff, $ada, now()->addHour()), $this->assign($client, $staff)][0],
            'assignment to the group' => [$this->addMember($staff, $ada), $this->assign($client, $staff, now()->addHour())][1],
        };
        $this->assertWhoMayUse($client, $ada);

        $row->forceFill(['ended_at' => now()])->save();
        $this->assertWhoMayUse($client);

        $row->forceFill(['ended_at' => null])->save();
        $this->assertWhoMayUse($client, $ada);
    }

    public function test_the_clients_a_person_may_use_are_each_listed_once_and_none_revoked(): void
    {
        $ada = $this->person('Ada');
        $staff = $this->group('staff');
        $this->addMember($staff, $ada);
        $open = $this->client('open', ClientAccess::Everyone);
        $toAda = $this->client('to-ada');
        $toTheGroup = $this->client('to-the-group');
        $toBoth = $this->client('to-both');
        $this->client('closed');
        $this->client('revoked', ClientAccess::Everyone)->forceFill(['revoked' => true])->save();
        $this->assign($toAda, $ada);
        $this->assign($toTheGroup, $staff);
        $this->assign($toBoth, $ada);
        $this->assign($toBoth, $staff);

        $clients = app(Access::class)->clientsUsableBy((string) $ada->getKey())->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$open->id, $toAda->id, $toTheGroup->id, $toBoth->id], $clients);
    }

    public function test_anyone_may_use_a_client_open_to_everyone_or_with_a_person_or_a_groups_member_assigned(): void
    {
        $access = app(Access::class);
        $staff = $this->group('staff');
        $toAPerson = $this->client('to-a-person');
        $toAGroup = $this->client('to-a-group');
        $this->assign($toAPerson, $this->person('Ada'));
        $this->assign($toAGroup, $staff);

        $this->assertTrue($access->anyoneMayUse($this->client('open', ClientAccess::Everyone)));
        $this->assertFalse($access->anyoneMayUse($this->client('closed')));
        $this->assertTrue($access->anyoneMayUse($toAPerson));
        $this->assertFalse($access->anyoneMayUse($toAGroup), 'A group without members.');

        $this->addMember($staff, $this->person('Bob'));
        $this->assertTrue($access->anyoneMayUse($toAGroup));
    }

    public function test_deleting_a_person_takes_their_memberships_assignments_and_requests_with_them(): void
    {
        $client = $this->client('app');
        $ada = $this->person('Ada');
        $bob = $this->person('Bob');
        [$adaId, $bobId] = [(string) $ada->getKey(), (string) $bob->getKey()];
        $staff = $this->group('staff');
        $this->addMember($staff, $ada);
        $this->addMember($staff, $bob)->forceFill(['added_by' => $adaId])->save();
        $this->assign($client, $ada);
        $this->assign($client, $bob)->forceFill(['requested_by' => $bobId, 'approved_by' => $adaId])->save();
        $this->assign($client, $staff);
        $this->request($client, $ada);
        $this->request($client, $bob)->forceFill(['decided_by' => $adaId])->save();

        $ada->delete();

        $this->assertSame(0, GroupMember::query()->where('user_id', $adaId)->count());
        $this->assertSame(0, ClientAssignment::query()->where('user_id', $adaId)->count());
        $this->assertSame(0, AccessRequest::query()->where('user_id', $adaId)->count());
        $this->assertSame($adaId, GroupMember::query()->where('user_id', $bobId)->sole()->added_by);
        $this->assertSame($adaId, ClientAssignment::query()->where('user_id', $bobId)->sole()->approved_by);
        $this->assertSame($adaId, AccessRequest::query()->where('user_id', $bobId)->sole()->decided_by);
        $this->assertSame(1, ClientAssignment::query()->where('group_id', $staff->id)->count());
        $this->assertTrue(app(Access::class)->mayUse($bobId, $client));
    }

    /**
     * Exactly these of the test's people may use the client now, by each of
     * Access's three answers, once everyone has signed in to it.
     */
    private function assertWhoMayUse(Client $client, User ...$allowed): void
    {
        $access = app(Access::class);
        $allowedIds = array_map(fn (User $person) => (string) $person->getKey(), $allowed);

        foreach ($this->people as $person) {
            app(Subjects::class)->grant($client, $person);
            $id = (string) $person->getKey();
            $mayUse = in_array($id, $allowedIds, true);

            $this->assertSame($mayUse, $access->mayUse($id, $client), "mayUse() for person {$id}");
            $this->assertSame($mayUse ? [$client->id] : [], $access->clientsUsableBy($id)->whereKey($client->id)->pluck('id')->all(), "clientsUsableBy() for person {$id}");
        }

        $grantHolders = DB::table('lanyard_grants')->whereIn('user_id', $access->peopleWhoMayUse($client))->distinct()->pluck('user_id')->all();
        $this->assertEqualsCanonicalizing($allowedIds, $grantHolders, 'peopleWhoMayUse(), in a whereIn');
    }

    private function client(string $name, ?ClientAccess $access = null): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: $name,
            redirectUris: ["https://{$name}.example/callback"],
            access: $access,
        ));
    }

    private function person(string $name): User
    {
        return $this->people[] = User::fixture($name);
    }

    private function group(string $name): Group
    {
        return Group::query()->forceCreate(['name' => $name, 'display_name' => ucfirst($name)]);
    }

    private function addMember(Group $group, User $person, ?CarbonInterface $expiresAt = null): GroupMember
    {
        return GroupMember::query()->forceCreate(['group_id' => $group->id, 'user_id' => (string) $person->getKey(), 'expires_at' => $expiresAt]);
    }

    private function assign(Client $client, Group|User $assignee, ?CarbonInterface $expiresAt = null): ClientAssignment
    {
        return ClientAssignment::query()->forceCreate([
            'client_id' => $client->id,
            ...$assignee instanceof Group ? ['group_id' => $assignee->id] : ['user_id' => (string) $assignee->getKey()],
            'expires_at' => $expiresAt,
        ]);
    }

    private function request(Client $client, User $person): AccessRequest
    {
        return AccessRequest::query()->forceCreate(['client_id' => $client->id, 'user_id' => (string) $person->getKey()]);
    }
}
