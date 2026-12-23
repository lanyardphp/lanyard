<?php

namespace Lanyard\Tests\Feature;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Lanyard\Access\AccessReviews;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\ExpiredAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Access\ReviewDecision;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\SecurityEvents\SendLogoutToken;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use RuntimeException;

/**
 * Every way of losing access signs the person out of that app alone: their
 * tokens there revoked, one logout token for each of their IdP sessions there,
 * nothing to any other app, and every IdP session left on. Someone with another
 * path to the app hasn't lost it. Only those who have signed in to the app are
 * told about.
 *
 * @phpstan-type SignIn array{access_token: string, sid: string, client: Client}
 */
final class RemovalTest extends TestCase
{
    use SignsIn;

    private Client $appA;

    private Client $appB;

    private Client $openApp;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        $this->appA = $this->registerApp('app-a');
        $this->appB = $this->registerApp('app-b');
        $this->openApp = $this->registerApp('open-app');
        app(Assignments::class)->setAccess($this->appA, ClientAccess::Assigned, null);
        app(Assignments::class)->setAccess($this->appB, ClientAccess::Assigned, null);
        app(Groups::class)->create('staff', null, null);
        app(Groups::class)->create('ops', null, null);
    }

    public function test_a_membership_removed_signs_the_person_out_of_each_app_the_group_gave_them_and_nowhere_else(): void
    {
        $ada = $this->member('staff', 'Ada');
        $bob = $this->member('staff', 'Bob');
        $this->member('staff', 'Cy');
        $this->assignGroup('staff', $this->appA, $this->appB);
        $bobAtA = $this->signIn($bob, $this->appA)[0];
        [$adaAtA, $adaAtB, $adaAtOpenApp] = $this->signIn($ada, $this->appA, $this->appB, $this->openApp);

        $this->assertTrue(app(Members::class)->remove('staff', $ada->email, null));

        $this->assertEqualsCanonicalizing([['Ada', 'app-a'], ['Ada', 'app-b']], $this->accessRemoved());
        $this->assertSignedOutOf([$adaAtA, $adaAtB], kept: [$adaAtOpenApp, $bobAtA]);
        $this->get($this->authorizeUrl($this->appA))->assertForbidden()->assertSeeText('Back to app-a');
    }

    public function test_a_groups_assignment_removed_signs_its_members_out_of_that_app_alone(): void
    {
        $ada = $this->member('staff', 'Ada');
        $bob = $this->member('staff', 'Bob');
        $this->assignGroup('staff', $this->appA, $this->appB);
        [$adaAtA, $adaAtB] = $this->signIn($ada, $this->appA, $this->appB);
        [$bobAtA, $bobAtB] = $this->signIn($bob, $this->appA, $this->appB);

        $this->assertTrue(app(Assignments::class)->unassignGroup($this->appA, 'staff', null));

        $this->assertEqualsCanonicalizing([['Ada', 'app-a'], ['Bob', 'app-a']], $this->accessRemoved());
        $this->assertSignedOutOf([$adaAtA, $bobAtA], kept: [$adaAtB, $bobAtB]);
    }

    public function test_a_person_unassigned_is_signed_out_of_that_app_alone(): void
    {
        $ada = User::fixture('Ada');
        app(Assignments::class)->assignPerson($this->appA, $ada->email, null, null);
        app(Assignments::class)->assignPerson($this->appB, $ada->email, null, null);
        [$atA, $atB] = $this->signIn($ada, $this->appA, $this->appB);

        $this->assertTrue(app(Assignments::class)->unassignPerson($this->appA, $ada->email, null));

        $this->assertSame([['Ada', 'app-a']], $this->accessRemoved());
        $this->assertSignedOutOf([$atA], kept: [$atB]);
    }

    public function test_a_group_deleted_signs_its_members_out_of_each_app_it_gave_them(): void
    {
        $ada = $this->member('staff', 'Ada');
        $bob = $this->member('ops', 'Bob');
        $this->assignGroup('staff', $this->appA, $this->appB);
        $this->assignGroup('ops', $this->appA);
        [$adaAtA, $adaAtB] = $this->signIn($ada, $this->appA, $this->appB);
        $bobAtA = $this->signIn($bob, $this->appA)[0];

        app(Groups::class)->delete('staff', null);

        $this->assertEqualsCanonicalizing([['Ada', 'app-a'], ['Ada', 'app-b']], $this->accessRemoved());
        $this->assertSignedOutOf([$adaAtA, $adaAtB], kept: [$bobAtA]);
    }

    public function test_closing_an_app_to_everyone_signs_out_whoever_it_doesnt_assign(): void
    {
        $assigned = User::fixture('Assigned');
        $staffer = $this->member('staff', 'Staffer');
        $nobody = User::fixture('Nobody');
        app(Assignments::class)->assignPerson($this->openApp, $assigned->email, null, null);
        $this->assignGroup('staff', $this->openApp);
        $kept = [$this->signIn($assigned, $this->openApp)[0], $this->signIn($staffer, $this->openApp)[0]];
        $nobodyAtOpenApp = $this->signIn($nobody, $this->openApp)[0];

        $lost = app(Assignments::class)->setAccess($this->openApp, ClientAccess::Assigned, null);

        $this->assertSame([(string) $nobody->getKey()], $lost);
        $this->assertSame([['Nobody', 'open-app']], $this->accessRemoved());
        $this->assertSignedOutOf([$nobodyAtOpenApp], kept: $kept);
    }

    /** A seeder registering the app again, by its ID, as assigned closes it as setAccess() does. */
    public function test_registering_an_app_open_to_everyone_again_as_assigned_signs_out_whoever_it_doesnt_assign(): void
    {
        $assigned = User::fixture('Assigned');
        $nobody = User::fixture('Nobody');
        app(Assignments::class)->assignPerson($this->openApp, $assigned->email, null, null);
        $kept = $this->signIn($assigned, $this->openApp);
        $nobodyAtOpenApp = $this->signIn($nobody, $this->openApp)[0];

        app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'open-app',
            redirectUris: ['https://open-app.example/callback'],
            backchannelLogoutUri: 'https://open-app.example/backchannel',
            id: $this->openApp->id,
            secret: $this->secretOf('open-app'),
            access: ClientAccess::Assigned,
        ));

        $this->assertSame(ClientAccess::Assigned, $this->openApp->refresh()->access);
        $this->assertSame([['Nobody', 'open-app']], $this->accessRemoved());
        $this->assertSignedOutOf([$nobodyAtOpenApp], kept: $kept);
    }

    /**
     * A code redeemed while a removal of its person's access is under way
     * either waits for the removal or makes it wait: PostgreSQL's read
     * committed would otherwise let the exchange read the access the
     * removal is taking away, and the removal miss the token and the sid
     * the exchange writes meanwhile. The token endpoint reads the client
     * with a shared lock before it asks about access, in the transaction
     * that records the sign in, and a removal locks the client for update
     * before it reads who lost access.
     */
    public function test_the_token_endpoint_and_a_removal_lock_the_client_against_each_other(): void
    {
        $locks = match (DB::connection()->getDriverName()) {
            'pgsql' => ['shared' => ' for share', 'update' => ' for update'],
            'mysql', 'mariadb' => ['shared' => ' lock in share mode', 'update' => ' for update'],
            default => $this->markTestSkipped('SQLite takes no row locks: it lets one writer in at a time.'),
        };
        $ada = $this->member('staff', 'Ada');
        $this->assignGroup('staff', $this->appA);
        $this->host()->signIn($ada);
        $code = $this->codeFor($this->appA);
        $outside = DB::transactionLevel();

        $exchange = $this->queriesDuring(fn () => $this->redeem($this->appA, $code)->assertOk());

        $locked = $this->firstOf($exchange, fn (array $query) => str_contains($query['sql'], 'lanyard_clients') && str_ends_with($query['sql'], $locks['shared']));
        $asked = $this->firstOf($exchange, fn (array $query) => str_contains($query['sql'], 'lanyard_client_assignments'));
        $recorded = $this->firstOf($exchange, fn (array $query) => str_starts_with($query['sql'], 'insert') && str_contains($query['sql'], 'lanyard_session_clients'));
        $this->assertTrue($locked < $asked && $asked < $recorded, 'The client is locked before access is asked, and the sign in recorded after.');
        $this->assertGreaterThan($outside, min($exchange[$locked]['level'], $exchange[$asked]['level'], $exchange[$recorded]['level']), 'In a transaction of its own.');

        $removal = $this->queriesDuring(fn () => app(Members::class)->remove('staff', $ada->email, null));

        $lockedForUpdate = $this->firstOf($removal, fn (array $query) => str_contains($query['sql'], 'lanyard_clients') && str_ends_with($query['sql'], $locks['update']));
        $revoked = $this->firstOf($removal, fn (array $query) => str_starts_with($query['sql'], 'update') && str_contains($query['sql'], 'lanyard_access_tokens'));
        $this->assertLessThan($revoked, $lockedForUpdate, 'The client is locked before anyone is signed out of it.');
    }

    /**
     * Every removal locks its clients before it reads anything in its
     * transaction, the assignment, membership or clients it changes too: on
     * MySQL's repeatable read a plain read first would fix the snapshot the
     * removal later reads who lost access from, and a first sign in that
     * committed before the lock would be missed, its tokens left unrevoked
     * and no logout token owed. Run on every database: the order shows on
     * SQLite too, the locks themselves on PostgreSQL and MySQL only.
     */
    public function test_every_removal_locks_its_clients_before_it_reads_anything(): void
    {
        $ada = $this->member('staff', 'Ada');
        $bob = User::fixture('Bob');
        $this->assignGroup('staff', $this->appA, $this->appB);
        $this->assignGroup('ops', $this->appA);
        app(Assignments::class)->assignPerson($this->appA, $bob->email, null, null);
        $this->signIn($ada, $this->appA, $this->appB);

        $this->assertLocksFirst(fn () => app(Assignments::class)->unassignPerson($this->appA, $bob->email, null), [$this->appA], 'Unassigning a person');
        $this->assertLocksFirst(fn () => app(Assignments::class)->unassignGroup($this->appA, 'ops', null), [$this->appA], 'Unassigning a group');
        $this->assertLocksFirst(fn () => app(Assignments::class)->replaceGroups($this->appA, ['staff'], null), [$this->appA], 'Replacing the groups');
        $this->assertLocksFirst(fn () => app(Members::class)->remove('staff', $ada->email, null), [$this->appA, $this->appB], 'Removing a member');
        app(Members::class)->add('staff', $ada->email, null, null);
        $this->assertLocksFirst(fn () => app(Groups::class)->delete('staff', null), [$this->appA, $this->appB], 'Deleting a group');
        $this->assertLocksFirst(fn () => app(Assignments::class)->setAccess($this->openApp, ClientAccess::Assigned, null), [$this->openApp], 'Closing a client');
        app(Assignments::class)->setAccess($this->openApp, ClientAccess::Everyone, null);
        $this->assertLocksFirst(fn () => app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'open-app',
            redirectUris: ['https://open-app.example/callback'],
            backchannelLogoutUri: 'https://open-app.example/backchannel',
            id: $this->openApp->id,
            secret: $this->secretOf('open-app'),
            access: ClientAccess::Assigned,
        )), [$this->openApp], 'Registering a client again, closed');
        app(Assignments::class)->setAccess($this->openApp, ClientAccess::Everyone, null);
        $this->assertLocksFirst(fn () => Artisan::call('lanyard:client-settings', ['client-id' => $this->openApp->id, '--access' => 'ops']), [$this->openApp], 'lanyard:client-settings --access');

        $cy = User::fixture('Cy');
        app(Groups::class)->create('staff', null, null);
        $this->assignGroup('staff', $this->appA, $this->appB);
        app(Members::class)->add('staff', $cy->email, '+10 minutes', null);
        app(Assignments::class)->assignPerson($this->appA, $cy->email, '+10 minutes', null);
        $this->travel(11)->minutes();
        $this->assertLocksFirst(fn () => app(ExpiredAccess::class)->end(), [$this->appA, $this->appB], 'The sweep ending a membership');
        $this->assertSame([], ClientAssignment::query()->whereNotNull('user_id')->whereNull('ended_at')->pluck('id')->all(), 'And the assignment, under its own lock.');
    }

    /**
     * Assigning a group locks the client and then the group, the order a
     * removal of a member takes them in (clients, then group, then what it
     * reads): an assignment can't commit after the removal read the group's
     * clients and leave a sign in there it doesn't see.
     */
    public function test_assigning_a_group_and_removing_a_member_lock_the_clients_then_the_group(): void
    {
        $ada = $this->member('staff', 'Ada');
        $outside = DB::transactionLevel();
        $inside = fn (array $queries) => array_values(array_map(fn (array $query) => str_replace(['"', '`'], '', $query['sql']), array_filter($queries, fn (array $query) => $query['level'] > $outside)));

        $assigning = $inside($this->queriesDuring(fn () => $this->assignGroup('staff', $this->appA)));
        $this->assertStringStartsWith('select * from lanyard_clients where id in (', $assigning[0]);
        $this->assertStringStartsWith('select * from lanyard_groups where', $assigning[1]);
        $this->assertStringStartsWith('insert into lanyard_client_assignments', $assigning[2]);

        $removing = $inside($this->queriesDuring(fn () => app(Members::class)->remove('staff', $ada->email, null)));
        $this->assertStringStartsWith('select * from lanyard_clients where id in (', $removing[0]);
        $this->assertStringStartsWith('select * from lanyard_groups where', $removing[1]);
    }

    /**
     * A client assigned to the group after the read before the transaction
     * (here, as the locks are taken) is locked too: the transaction begins
     * again with it, so its snapshot still comes after every lock.
     */
    public function test_a_client_assigned_to_the_group_while_a_member_is_removed_is_locked_before_anything_is_read(): void
    {
        $ada = $this->member('staff', 'Ada');
        $this->assignGroup('staff', $this->appA);
        $this->signIn($ada, $this->appA);
        $outside = DB::transactionLevel();
        $assigning = false;
        DB::listen(function (QueryExecuted $query) use (&$assigning, $outside) {
            if (! $assigning && $query->connection->transactionLevel() > $outside && $this->isLockOfClients($query)) {
                $assigning = true;
                ClientAssignment::query()->insert(['client_id' => $this->appB->id, 'group_id' => GroupMember::query()->value('group_id')]);
            }
        });
        $locked = [];
        DB::listen(function (QueryExecuted $query) use (&$locked, $outside) {
            if ($query->connection->transactionLevel() > $outside && $this->isLockOfClients($query)) {
                $locked[] = $query->bindings;
            }
        });

        $this->assertTrue(app(Members::class)->remove('staff', $ada->email, null));

        $this->assertSame([[$this->appA->id], [$this->appA->id, $this->appB->id]], array_slice($locked, 0, 2), 'Begun again with app B locked too.');
        $this->assertSame([['Ada', 'app-a']], $this->accessRemoved());
    }

    /**
     * A removal decided in an access review locks the clients before it
     * decides the item or reads anything, as the removal alone does: else
     * MySQL's snapshot would be fixed before the lock, and a group's
     * deletion (clients, then the group, then its reviews' items) and the
     * decision would take the locks in opposite orders.
     */
    public function test_a_removal_decided_in_an_access_review_locks_its_clients_before_anything_else(): void
    {
        $ada = $this->member('staff', 'Ada');
        $bob = User::fixture('Bob');
        $this->assignGroup('staff', $this->appA, $this->appB);
        app(Assignments::class)->assignPerson($this->appA, $bob->email, null, null);
        $reviews = app(AccessReviews::class);
        [$adaInStaff] = $reviews->items($reviews->start(app(Groups::class)->named('staff'), null));
        [$bobAtA] = $reviews->items($reviews->start($this->appA, null));

        $this->assertLocksFirst(fn () => $reviews->decide($adaInStaff->id, ReviewDecision::Remove, 'Left', null), [$this->appA, $this->appB], 'Removing a member in a review');
        $this->assertLocksFirst(fn () => $reviews->decide($bobAtA->id, ReviewDecision::Remove, 'Left', null), [$this->appA], 'Unassigning a person in a review');
    }

    public function test_taking_a_group_off_an_apps_list_signs_its_members_out_of_it(): void
    {
        $ada = $this->member('staff', 'Ada');
        $bob = $this->member('ops', 'Bob');
        $this->assignGroup('staff', $this->appA);
        $this->assignGroup('ops', $this->appA);
        $adaAtA = $this->signIn($ada, $this->appA)[0];
        $bobAtA = $this->signIn($bob, $this->appA)[0];

        $lost = app(Assignments::class)->replaceGroups($this->appA, ['ops'], null);

        $this->assertSame([(string) $ada->getKey()], $lost);
        $this->assertSame([['Ada', 'app-a']], $this->accessRemoved());
        $this->assertSignedOutOf([$adaAtA], kept: [$bobAtA]);
    }

    public function test_with_another_path_to_the_app_losing_one_signs_nobody_out(): void
    {
        $ada = $this->member('staff', 'Ada');
        app(Members::class)->add('ops', $ada->email, null, null);
        $bob = $this->member('staff', 'Bob');
        app(Assignments::class)->assignPerson($this->appA, $bob->email, null, null);
        $this->assignGroup('staff', $this->appA);
        $this->assignGroup('ops', $this->appA);
        $kept = [$this->signIn($ada, $this->appA)[0], $this->signIn($bob, $this->appA)[0]];

        app(Members::class)->remove('staff', $ada->email, null);
        app(Members::class)->add('staff', $ada->email, null, null);
        app(Assignments::class)->unassignGroup($this->appA, 'staff', null);
        $this->assignGroup('staff', $this->appA);
        app(Groups::class)->delete('staff', null);
        app(Assignments::class)->replaceGroups($this->appA, ['ops'], null);

        $this->assertSame([], $this->accessRemoved());
        $this->assertSignedOutOf([], kept: $kept);

        app(Assignments::class)->unassignPerson($this->appA, $bob->email, null);

        $this->assertSame([['Bob', 'app-a']], $this->accessRemoved());
        $this->assertSignedOutOf([$kept[1]], kept: [$kept[0]]);
    }

    /** Cy keeps a grant after losing access, and each later removal leaves Cy alone. */
    public function test_someone_who_lost_access_is_not_signed_out_again_by_the_removals_that_follow(): void
    {
        $cy = User::fixture('Cy');
        $ada = $this->member('staff', 'Ada');
        $bob = $this->member('ops', 'Bob');
        app(Assignments::class)->assignPerson($this->appA, $cy->email, null, null);
        $this->assignGroup('staff', $this->appA);
        $this->assignGroup('ops', $this->appA);
        $signIns = [$this->signIn($cy, $this->appA)[0], $this->signIn($ada, $this->appA)[0], $this->signIn($bob, $this->appA)[0]];

        app(Assignments::class)->unassignPerson($this->appA, $cy->email, null);
        app(Members::class)->remove('staff', $ada->email, null);
        app(Assignments::class)->unassignGroup($this->appA, 'ops', null);
        app(Groups::class)->delete('staff', null);
        app(Assignments::class)->replaceGroups($this->appA, [], null);
        app(Assignments::class)->setAccess($this->appA, ClientAccess::Assigned, null);

        $this->assertSame([['Cy', 'app-a'], ['Ada', 'app-a'], ['Bob', 'app-a']], $this->accessRemoved());
        $this->assertSignedOutOf($signIns, kept: []);
    }

    /**
     * The membership expired, and nothing signed Ada out for it yet: taking
     * the row away leaves nothing that would, so the removal does.
     */
    public function test_removing_a_path_that_had_expired_still_signs_out_those_it_reached(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        app(Members::class)->add('staff', $ada->email, '+1 hour', null);
        $this->assignGroup('staff', $this->appA);
        $atA = $this->signIn($ada, $this->appA)[0];
        $this->travel(1)->hour();

        app(Members::class)->remove('staff', $ada->email, null);

        $this->assertSame([['Ada', 'app-a']], $this->accessRemoved());
        $this->assertSignedOutOf([$atA], kept: []);
    }

    public function test_more_than_a_thousand_people_losing_access_are_each_signed_out_once(): void
    {
        $userIds = array_map(fn (int $n) => "person-{$n}", range(1, 1001));

        foreach (array_chunk($userIds, 250) as $chunk) {
            DB::table('lanyard_grants')->insert(array_map(fn (string $userId) => ['user_id' => $userId, 'client_id' => $this->openApp->id, 'sub' => "sub-{$userId}"], $chunk));
        }

        $lost = app(Assignments::class)->setAccess($this->openApp, ClientAccess::Assigned, null);

        $this->assertEqualsCanonicalizing($userIds, $lost);
        $this->assertEqualsCanonicalizing($userIds, DB::table('lanyard_security_events')->where('type', SecurityEvents::ACCESS_REMOVED)->pluck('user_id')->all());
    }

    /**
     * Ada is in staff for ten minutes: the sweep a second before leaves her
     * signed in, and the sweep at the moment itself signs her out of the two
     * apps staff gives her, and keeps the membership with its expiry.
     */
    public function test_an_expired_membership_signs_the_person_out_at_the_sweep_from_the_moment_it_expires(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        app(Members::class)->add('staff', $ada->email, '+10 minutes', null);
        $this->assignGroup('staff', $this->appA, $this->appB);
        [$atA, $atB, $atOpenApp] = $this->signIn($ada, $this->appA, $this->appB, $this->openApp);

        $this->travel(599)->seconds();
        $this->sweep();

        $this->assertSame([], $this->accessRemoved());
        $this->assertSignedOutOf([], kept: [$atA, $atB, $atOpenApp]);

        $this->travel(1)->seconds();
        $this->sweep();

        $this->assertEqualsCanonicalizing([['Ada', 'app-a'], ['Ada', 'app-b']], $this->accessRemoved());
        $this->assertSignedOutOf([$atA, $atB], kept: [$atOpenApp]);
        $membership = GroupMember::query()->sole();
        $this->assertSame([now()->toDateTimeString(), now()->toDateTimeString()], [$membership->expires_at?->toDateTimeString(), $membership->ended_at?->toDateTimeString()]);
    }

    public function test_an_expired_group_assignment_signs_its_members_out_of_that_app_alone_at_the_sweep(): void
    {
        $this->freezeSecond();
        $ada = $this->member('staff', 'Ada');
        $bob = $this->member('staff', 'Bob');
        app(Assignments::class)->assignGroup($this->appA, 'staff', '+10 minutes', null);
        $this->assignGroup('staff', $this->appB);
        [$adaAtA, $adaAtB] = $this->signIn($ada, $this->appA, $this->appB);
        [$bobAtA, $bobAtB] = $this->signIn($bob, $this->appA, $this->appB);

        $this->travel(10)->minutes();
        $this->sweep();

        $this->assertEqualsCanonicalizing([['Ada', 'app-a'], ['Bob', 'app-a']], $this->accessRemoved());
        $this->assertSignedOutOf([$adaAtA, $bobAtA], kept: [$adaAtB, $bobAtB]);
        $this->assertSame(now()->toDateTimeString(), ClientAssignment::query()->where('client_id', $this->appA->id)->sole()->ended_at?->toDateTimeString());
    }

    public function test_an_expired_person_assignment_signs_them_out_of_that_app_alone_at_the_sweep(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        app(Assignments::class)->assignPerson($this->appA, $ada->email, '+10 minutes', null);
        app(Assignments::class)->assignPerson($this->appB, $ada->email, null, null);
        [$atA, $atB] = $this->signIn($ada, $this->appA, $this->appB);

        $this->travel(10)->minutes();
        $this->sweep();

        $this->assertSame([['Ada', 'app-a']], $this->accessRemoved());
        $this->assertSignedOutOf([$atA], kept: [$atB]);
    }

    public function test_with_another_path_to_the_app_an_expiry_signs_nobody_out(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        app(Members::class)->add('staff', $ada->email, '+10 minutes', null);
        app(Assignments::class)->assignPerson($this->appA, $ada->email, null, null);
        $this->assignGroup('staff', $this->appA);
        $atA = $this->signIn($ada, $this->appA)[0];

        $this->travel(10)->minutes();
        $this->sweep();

        $this->assertSame([], $this->accessRemoved());
        $this->assertSignedOutOf([], kept: [$atA]);
    }

    /** Both of Ada's paths lapse before the sweep: each one's row is an access.removed event, and her session at the app gets one logout token. */
    public function test_two_paths_that_expire_together_send_one_logout_token_per_session(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        app(Members::class)->add('staff', $ada->email, '+10 minutes', null);
        app(Assignments::class)->assignPerson($this->appA, $ada->email, '+10 minutes', null);
        $this->assignGroup('staff', $this->appA);
        $atA = $this->signIn($ada, $this->appA)[0];

        $this->travel(10)->minutes();
        $this->sweep();

        $this->assertSignedOutOf([$atA], kept: []);
    }

    public function test_the_sweep_run_twice_signs_out_once(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        app(Members::class)->add('staff', $ada->email, '+10 minutes', null);
        $this->assignGroup('staff', $this->appA);
        $atA = $this->signIn($ada, $this->appA)[0];
        $this->travel(10)->minutes();

        $this->sweep();
        $this->travel(1)->minutes();
        $this->sweep();

        $this->assertSignedOutOf([$atA], kept: []);
        $this->assertSame(1, DB::table('lanyard_security_events')->count(), 'One event, the access.removed one.');
        $this->assertSame([['Ada', 'app-a']], $this->accessRemoved());
    }

    /**
     * The first run fails at its second row, the second event it records,
     * as a deadlock would: Ada's row stays done, Bob's rolls back with his
     * sign-out, and the next run does Bob's alone.
     */
    public function test_a_sweep_that_fails_part_way_leaves_the_rest_to_the_next_run(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        $bob = User::fixture('Bob');
        app(Members::class)->add('staff', $ada->email, '+10 minutes', null);
        $this->assignGroup('staff', $this->appA);
        app(Assignments::class)->assignPerson($this->appA, $bob->email, '+10 minutes', null);
        $adaAtA = $this->signIn($ada, $this->appA)[0];
        $bobAtA = $this->signIn($bob, $this->appA)[0];
        $this->travel(10)->minutes();
        $events = 0;
        DB::connection()->beforeExecuting(function (string $query) use (&$events) {
            if (str_starts_with($query, 'insert') && str_contains($query, 'lanyard_security_events') && ++$events === 2) {
                throw new RuntimeException('Failing on purpose, as a deadlock would.');
            }
        });

        try {
            $this->sweep();
            $this->fail('The sweep should have failed at its second row.');
        } catch (RuntimeException $failure) {
            $this->assertSame('Failing on purpose, as a deadlock would.', $failure->getMessage());
        }

        $this->assertSame([['Ada', 'app-a']], $this->accessRemoved());
        $this->assertSignedOutOf([$adaAtA], kept: []);
        $this->assertNull(ClientAssignment::query()->where('user_id', $bob->getKey())->sole()->ended_at, 'Bob\'s row is left for the next run.');

        $this->sweep();

        $this->assertSame([['Ada', 'app-a'], ['Bob', 'app-a']], $this->accessRemoved());
        $this->assertSignedOutOf([$adaAtA, $bobAtA], kept: []);
    }

    public function test_the_sweeps_queued_logout_token_holds_only_the_deliverys_id(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        app(Members::class)->add('staff', $ada->email, '+10 minutes', null);
        $this->assignGroup('staff', $this->appA);
        $sid = $this->signIn($ada, $this->appA)[0]['sid'];
        $this->travel(10)->minutes();
        Queue::fake();

        $this->sweep();

        $delivery = DB::table('lanyard_event_deliveries')->join('lanyard_session_clients', 'lanyard_session_clients.id', '=', 'session_client_id')->where('sid', $sid)->sole(['lanyard_event_deliveries.id', 'sub']);
        $pushed = Queue::pushedJobs()[SendLogoutToken::class] ?? [];
        $this->assertSame([(int) $delivery->id], array_map(fn (array $push) => $push['job']->deliveryId, $pushed));
        $payload = serialize($pushed[0]['job']);

        foreach ([$ada->email, $sid, (string) $delivery->sub, $this->appA->id, 'Ada'] as $identifying) {
            $this->assertStringNotContainsString($identifying, $payload);
        }
    }

    /**
     * The sweep signed each of them out, and each removal that follows takes
     * away a row the sweep ended: an assignment of Ada's own, Bob's
     * membership, and the assignments of ops (Cy's group) and temps (Dee's),
     * the last by an access list without it.
     */
    public function test_removing_what_the_sweep_ended_signs_nobody_out_again(): void
    {
        $this->freezeSecond();
        app(Groups::class)->create('temps', null, null);
        $ada = User::fixture('Ada');
        $bob = User::fixture('Bob');
        $cy = $this->member('ops', 'Cy');
        $dee = $this->member('temps', 'Dee');
        app(Assignments::class)->assignPerson($this->appA, $ada->email, '+10 minutes', null);
        app(Members::class)->add('staff', $bob->email, '+10 minutes', null);
        $this->assignGroup('staff', $this->appA);
        app(Assignments::class)->assignGroup($this->appA, 'ops', '+10 minutes', null);
        app(Assignments::class)->assignGroup($this->appA, 'temps', '+10 minutes', null);
        $signIns = [$this->signIn($ada, $this->appA)[0], $this->signIn($bob, $this->appA)[0], $this->signIn($cy, $this->appA)[0], $this->signIn($dee, $this->appA)[0]];
        $this->travel(10)->minutes();
        $this->sweep();

        app(Assignments::class)->unassignPerson($this->appA, $ada->email, null);
        app(Members::class)->remove('staff', $bob->email, null);
        app(Assignments::class)->unassignGroup($this->appA, 'ops', null);
        app(Assignments::class)->replaceGroups($this->appA, ['staff'], null);

        $this->assertEqualsCanonicalizing([['Ada', 'app-a'], ['Bob', 'app-a'], ['Cy', 'app-a'], ['Dee', 'app-a']], $this->accessRemoved());
        $this->assertSignedOutOf($signIns, kept: []);
    }

    /**
     * The sweep ended staff's assignment to app A and Fay's membership of
     * ops. Eve leaving staff signs her out of app B alone, and ops leaving
     * app A signs out Gus alone.
     */
    public function test_removing_a_path_through_something_the_sweep_ended_signs_nobody_out_again(): void
    {
        $this->freezeSecond();
        $eve = $this->member('staff', 'Eve');
        $fay = User::fixture('Fay');
        $gus = $this->member('ops', 'Gus');
        app(Members::class)->add('ops', $fay->email, '+10 minutes', null);
        app(Assignments::class)->assignGroup($this->appA, 'staff', '+10 minutes', null);
        $this->assignGroup('staff', $this->appB);
        $this->assignGroup('ops', $this->appA);
        [$eveAtA, $eveAtB] = $this->signIn($eve, $this->appA, $this->appB);
        $fayAtA = $this->signIn($fay, $this->appA)[0];
        $gusAtA = $this->signIn($gus, $this->appA)[0];
        $this->travel(10)->minutes();
        $this->sweep();

        app(Members::class)->remove('staff', $eve->email, null);
        app(Assignments::class)->unassignGroup($this->appA, 'ops', null);

        $this->assertEqualsCanonicalizing([['Eve', 'app-a'], ['Fay', 'app-a'], ['Eve', 'app-b'], ['Gus', 'app-a']], $this->accessRemoved());
        $this->assertSignedOutOf([$eveAtA, $eveAtB, $fayAtA, $gusAtA], kept: []);
    }

    /**
     * Signed in to these apps, in a browser and IdP session of their own.
     *
     * @return list<SignIn>
     */
    private function signIn(User $user, Client ...$clients): array
    {
        $this->host()->signIn($user);

        return array_map(fn (Client $client) => [...$this->signInTo($client), 'client' => $client], array_values($clients));
    }

    /**
     * The queries the closure runs, lowercased, with the transaction level
     * each ran at.
     *
     * @return list<array{sql: string, level: int}>
     */
    private function queriesDuring(Closure $run): array
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = ['sql' => strtolower($query->sql), 'level' => $query->connection->transactionLevel()];
        });

        $run();

        // A copy: the listener goes on adding to the array it holds.
        return $queries;
    }

    /**
     * @param  list<array{sql: string, level: int}>  $queries
     * @param  Closure(array{sql: string, level: int}): bool  $matches
     */
    private function firstOf(array $queries, Closure $matches): int
    {
        foreach ($queries as $index => $query) {
            if ($matches($query)) {
                return $index;
            }
        }

        $this->fail('No such query among: '.implode("\n", array_column($queries, 'sql')));
    }

    /**
     * The first query the closure runs inside its transaction locks these
     * clients for update, by ID, in ID order.
     *
     * @param  list<Client>  $clients
     */
    private function assertLocksFirst(Closure $run, array $clients, string $what): void
    {
        $outside = DB::transactionLevel();
        $bindings = [];
        DB::listen(function (QueryExecuted $query) use (&$bindings, $outside) {
            if ($query->connection->transactionLevel() > $outside) {
                $bindings[] = $query->bindings;
            }
        });
        $queries = array_values(array_filter($this->queriesDuring($run), fn (array $query) => $query['level'] > $outside));

        $this->assertNotSame([], $queries, "{$what} runs in a transaction of its own.");
        $first = str_replace(['"', '`'], '', $queries[0]['sql']);
        $this->assertStringStartsWith('select * from lanyard_clients where id in (', $first, "{$what} locks its clients before it reads anything else.");
        $this->assertSame(array_map(fn (Client $client) => $client->id, $clients), $bindings[0], "{$what} locks its clients in ID order.");

        if (in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
            $this->assertStringEndsWith(' for update', $first, "{$what} locks its clients for update.");
        }
    }

    /** Client's lockedForUpdate() query, not Groups::clientsOf()'s, which has the same start. */
    private function isLockOfClients(QueryExecuted $query): bool
    {
        $sql = str_replace(['"', '`'], '', strtolower($query->sql));

        return str_starts_with($sql, 'select * from lanyard_clients where id in (') && ! str_contains($sql, 'lanyard_client_assignments');
    }

    private function sweep(): void
    {
        $this->assertSame(0, Artisan::call('lanyard:sweep'));
    }

    private function member(string $group, string $name): User
    {
        $person = User::fixture($name);
        app(Members::class)->add($group, $person->email, null, null);

        return $person;
    }

    private function assignGroup(string $group, Client ...$clients): void
    {
        foreach ($clients as $client) {
            app(Assignments::class)->assignGroup($client, $group, null, null);
        }
    }

    /** @return list<array{string, string}> the person and the app each access.removed event names, by name, in order */
    private function accessRemoved(): array
    {
        $people = User::query()->pluck('name', 'id');
        $apps = Client::query()->pluck('name', 'id');

        return array_values(DB::table('lanyard_security_events')->where('type', SecurityEvents::ACCESS_REMOVED)->orderBy('id')->get()
            ->map(fn (object $event) => [(string) $people[$event->user_id], (string) $apps[$event->client_id]])
            ->all());
    }

    /**
     * Signed out of exactly these: one logout token for each, to its app
     * alone, and its access token revoked. The kept ones' tokens work, and
     * every IdP session goes on.
     *
     * @param  list<SignIn>  $signedOut
     * @param  list<SignIn>  $kept
     */
    private function assertSignedOutOf(array $signedOut, array $kept): void
    {
        $sent = [];

        foreach ([$this->appA, $this->appB, $this->openApp] as $client) {
            foreach ($this->logoutTokenSids($client) as $sid) {
                $sent[] = [$client->name, $sid];
            }
        }

        $this->assertEqualsCanonicalizing(array_map(fn (array $signIn) => [$signIn['client']->name, $signIn['sid']], $signedOut), $sent, 'One logout token per session, to that app alone.');

        foreach ($signedOut as $signIn) {
            $this->withToken($signIn['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        }

        foreach ($kept as $signIn) {
            $this->withToken($signIn['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
        }

        $this->assertSame(0, DB::table('lanyard_sessions')->whereNotNull('ended_at')->count(), 'Every IdP session goes on.');
    }

    private function authorizeUrl(Client $client): string
    {
        return route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', str_repeat('v', 43), true)),
            'code_challenge_method' => 'S256',
        ]);
    }
}
