<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\AccessReview;
use Lanyard\Access\AccessReviewItem;
use Lanyard\Access\AccessReviews;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\Group;
use Lanyard\Access\ReviewDecision;
use Lanyard\Models\Client;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;

/**
 * One-off access reviews (Lanyard\Access\AccessReviews) of a group's members
 * or an app's people: fixed at the start, each with their last sign in, and
 * each kept or removed once before the deadline. A removal takes the access
 * away as any removal does (Removals), and its audit row names the review;
 * at the deadline the unanswered are kept.
 *
 * @phpstan-type SignIn array{access_token: string, sid: string}
 */
final class AccessReviewsTest extends TestCase
{
    use SignsIn;

    private const string REASON = 'Left the payroll team';

    private AccessReviews $reviews;

    private Client $payroll;

    private Client $wiki;

    private Group $staff;

    private string $reviewer;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'));
        $this->reviews = app(AccessReviews::class);
        $this->payroll = $this->registerApp('payroll');
        $this->wiki = $this->registerApp('wiki');
        app(Assignments::class)->setAccess($this->payroll, ClientAccess::Assigned, null);
        app(Assignments::class)->setAccess($this->wiki, ClientAccess::Assigned, null);
        $this->staff = app(Groups::class)->create('staff', null, null);
        $this->reviewer = (string) User::fixture('Olu')->getKey();
    }

    public function test_a_member_removed_in_a_group_review_is_signed_out_of_the_groups_apps_and_the_row_names_the_review_and_the_reviewer(): void
    {
        $ada = $this->member('Ada');
        $bob = $this->member('Bob');
        app(Assignments::class)->assignGroup($this->payroll, 'staff', null, null);
        app(Assignments::class)->assignPerson($this->wiki, $ada->email, null, null);
        [$adaAtPayroll, $adaAtWiki] = $this->signIn($ada, $this->payroll, $this->wiki);
        [$bobAtPayroll] = $this->signIn($bob, $this->payroll);
        $review = $this->reviews->start($this->staff, $this->reviewer);
        $item = $this->itemOf($review->id, $ada);
        DB::table('lanyard_audit_events')->delete();

        $decided = $this->reviews->decide($item->id, ReviewDecision::Remove, '  '.self::REASON.' ', $this->reviewer);

        $this->assertSame([ReviewDecision::Remove, $this->reviewer, '2026-12-01 09:00:00'], [$decided->decision, $decided->decidedBy, $decided->decidedAt?->format('Y-m-d H:i:s')]);
        $this->assertFalse(app(Members::class)->of('staff')->contains('user_id', (string) $ada->getKey()));
        $this->assertSame([$adaAtPayroll['sid']], $this->logoutTokenSids($this->payroll), 'One logout token, for her session at the group\'s app.');
        $this->assertSame([], $this->logoutTokenSids($this->wiki));
        $this->assertTokenRevoked($adaAtPayroll);
        $this->assertTokenWorks($adaAtWiki);
        $this->assertTokenWorks($bobAtPayroll);
        $this->assertSame([
            [$this->reviewer, 'review_decided', (string) $ada->getKey(), null, $this->staff->id, ['review_id' => $review->id, 'item_id' => $item->id, 'decision' => 'remove'], self::REASON],
            [$this->reviewer, 'member_removed', (string) $ada->getKey(), null, $this->staff->id, ['group' => 'staff', 'review_id' => $review->id], null],
        ], $this->rows('review_decided', 'member_removed'));
    }

    public function test_a_person_removed_in_an_apps_review_is_unassigned_and_signed_out_of_that_app_alone(): void
    {
        $ada = User::fixture('Ada');
        app(Assignments::class)->assignPerson($this->payroll, $ada->email, null, null);
        app(Assignments::class)->assignPerson($this->wiki, $ada->email, null, null);
        [$atPayroll, $atWiki] = $this->signIn($ada, $this->payroll, $this->wiki);
        $review = $this->reviews->start($this->payroll, $this->reviewer);
        [$item] = $this->reviews->items($review);
        $this->assertSame(['2026-12-01 09:00:00', $this->payroll->id], [$item->lastSignInAt?->format('Y-m-d H:i:s'), $item->lastSignInClientId]);
        DB::table('lanyard_audit_events')->delete();

        $this->reviews->decide($item->id, ReviewDecision::Remove, self::REASON, $this->reviewer);

        $this->assertFalse(app(Assignments::class)->of($this->payroll)->contains('user_id', (string) $ada->getKey()));
        $this->assertSame([$atPayroll['sid']], $this->logoutTokenSids($this->payroll));
        $this->assertSame([], $this->logoutTokenSids($this->wiki));
        $this->assertTokenRevoked($atPayroll);
        $this->assertTokenWorks($atWiki);
        $this->assertSame([
            [$this->reviewer, 'review_decided', (string) $ada->getKey(), $this->payroll->id, null, ['review_id' => $review->id, 'item_id' => $item->id, 'decision' => 'remove'], self::REASON],
            [$this->reviewer, 'unassigned', (string) $ada->getKey(), $this->payroll->id, null, ['review_id' => $review->id], null],
        ], $this->rows('review_decided', 'unassigned'));
    }

    public function test_a_start_fixes_the_live_members_with_the_reviewer_and_a_deadline_fourteen_days_on_in_one_row(): void
    {
        $ada = $this->member('Ada');
        $bob = $this->member('Bob');
        app(Members::class)->add('staff', User::fixture('Expired')->email, '+1 minute', null);
        $this->travel(2)->minutes();
        DB::table('lanyard_audit_events')->delete();

        $review = $this->reviews->start($this->staff, $this->reviewer);
        $this->member('Late');

        $this->assertSame([$this->staff->id, null, $this->reviewer, '2026-12-01 09:02:00', '2026-12-15 09:02:00', false], [
            $review->groupId, $review->clientId, $review->startedBy, $review->startedAt->format('Y-m-d H:i:s'), $review->deadline->format('Y-m-d H:i:s'), $review->ended,
        ]);
        $this->assertEquals($review, $this->reviews->find($review->id));
        $this->assertEquals([$review], $this->reviews->all());
        $this->assertSame([(string) $ada->getKey(), (string) $bob->getKey()], array_map(fn (AccessReviewItem $item) => $item->userId, $this->reviews->items($review)));
        $this->assertSame([[null, null, null]], array_unique(array_map(fn (AccessReviewItem $item) => [$item->decision, $item->decidedBy, $item->decidedAt], $this->reviews->items($review)), SORT_REGULAR));
        $this->assertSame([
            [$this->reviewer, 'review_started', null, null, $this->staff->id, ['review_id' => $review->id, 'deadline' => '2026-12-15T09:02:00Z', 'items' => 2], null],
        ], $this->rows('review_started'));
    }

    /** An assignment that expired gives no access, though the sweep hasn't ended it yet. */
    public function test_an_apps_review_leaves_out_an_expired_assignment(): void
    {
        $ada = User::fixture('Ada');
        app(Assignments::class)->assignPerson($this->payroll, $ada->email, null, null);
        app(Assignments::class)->assignPerson($this->payroll, User::fixture('Expired')->email, '+1 minute', null);
        $this->travel(2)->minutes();

        $review = $this->reviews->start($this->payroll, $this->reviewer);

        $this->assertSame([(string) $ada->getKey()], array_map(fn (AccessReviewItem $item) => $item->userId, $this->reviews->items($review)));
    }

    public function test_a_deadline_given_has_to_be_in_the_future(): void
    {
        $this->assertSame('2026-12-08 09:00:00', $this->reviews->start($this->staff, null, CarbonImmutable::parse('2026-12-08 09:00:00', 'UTC'))->deadline->format('Y-m-d H:i:s'));

        $this->assertRefused(fn () => $this->reviews->start($this->staff, null, CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC')), 'deadline');
        $this->assertCount(1, $this->reviews->all());
    }

    /**
     * Their latest sign in at any app the group is assigned to when the
     * review starts, naming that app, or never; a sign in at another app, or
     * one after the start, doesn't count.
     */
    public function test_a_group_reviews_last_sign_in_is_the_latest_at_any_app_the_group_had_at_the_start(): void
    {
        $chat = $this->registerApp('chat');
        $ada = $this->member('Ada');
        $bob = $this->member('Bob');
        $cy = $this->member('Cy');
        app(Assignments::class)->assignGroup($this->payroll, 'staff', null, null);
        app(Assignments::class)->assignGroup($this->wiki, 'staff', null, null);
        $this->signIn($ada, $this->payroll);
        $this->signIn($cy, $this->payroll);
        $this->travel(1)->hours();
        $this->signIn($ada, $this->wiki);
        $this->travel(1)->hours();
        $this->signIn($ada, $chat);
        $this->signIn($bob, $chat);

        $review = $this->reviews->start($this->staff, $this->reviewer);
        $this->travel(1)->hours();
        app(Assignments::class)->assignGroup($chat, 'staff', null, null);
        $this->signIn($ada, $this->payroll);

        $this->assertSame([
            [(string) $ada->getKey(), '2026-12-01 10:00:00', $this->wiki->id],
            [(string) $bob->getKey(), null, null],
            [(string) $cy->getKey(), '2026-12-01 09:00:00', $this->payroll->id],
        ], array_map(fn (AccessReviewItem $item) => [$item->userId, $item->lastSignInAt?->format('Y-m-d H:i:s'), $item->lastSignInClientId], $this->reviews->items($review)));
    }

    /** The group's assignment to the wiki expired before the start, though the sweep hasn't ended it: a sign in there doesn't count. */
    public function test_a_group_reviews_last_sign_in_leaves_out_an_app_whose_assignment_to_the_group_expired(): void
    {
        $ada = $this->member('Ada');
        app(Assignments::class)->assignGroup($this->payroll, 'staff', null, null);
        app(Assignments::class)->assignGroup($this->wiki, 'staff', '+2 hours', null);
        $this->signIn($ada, $this->payroll);
        $this->travel(1)->hours();
        $this->signIn($ada, $this->wiki);
        $this->travel(2)->hours();

        $item = $this->itemOf($this->reviews->start($this->staff, $this->reviewer)->id, $ada);

        $this->assertSame(['2026-12-01 09:00:00', $this->payroll->id], [$item->lastSignInAt?->format('Y-m-d H:i:s'), $item->lastSignInClientId]);
    }

    public function test_an_item_is_decided_once(): void
    {
        $ada = $this->member('Ada');
        $review = $this->reviews->start($this->staff, $this->reviewer);
        $item = $this->itemOf($review->id, $ada);
        $grace = (string) User::fixture('Grace')->getKey();
        DB::table('lanyard_audit_events')->delete();

        $this->assertSame(ReviewDecision::Keep, $this->reviews->decide($item->id, ReviewDecision::Keep, null, $this->reviewer)->decision);
        $this->assertRefused(fn () => $this->reviews->decide($item->id, ReviewDecision::Remove, self::REASON, $grace), 'item');
        $this->assertRefused(fn () => $this->reviews->decide($item->id, ReviewDecision::Keep, null, $this->reviewer), 'item');

        $this->assertTrue(app(Members::class)->of('staff')->contains('user_id', (string) $ada->getKey()));
        $this->assertSame([ReviewDecision::Keep, $this->reviewer], [$this->reviews->item($item->id)?->decision, $this->reviews->item($item->id)?->decidedBy]);
        $this->assertSame([[$this->reviewer, 'review_decided', (string) $ada->getKey(), null, $this->staff->id, ['review_id' => $review->id, 'item_id' => $item->id, 'decision' => 'keep'], null]], $this->rows());
    }

    /** Both read the item undecided; the first to write it decides it, and the other finds it taken. */
    public function test_a_decision_whose_item_another_took_between_its_read_and_its_write_is_refused_and_removes_nobody(): void
    {
        $ada = $this->member('Ada');
        app(Assignments::class)->assignGroup($this->payroll, 'staff', null, null);
        [$atPayroll] = $this->signIn($ada, $this->payroll);
        $review = $this->reviews->start($this->staff, $this->reviewer);
        $item = $this->itemOf($review->id, $ada);
        $grace = (string) User::fixture('Grace')->getKey();
        DB::table('lanyard_audit_events')->delete();
        $raced = false;
        DB::listen(function (QueryExecuted $query) use (&$raced, $item, $grace) {
            if (! $raced && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'lanyard_access_review_items')) {
                $raced = true;
                $this->reviews->decide($item->id, ReviewDecision::Keep, null, $grace);
            }
        });

        $this->assertRefused(fn () => $this->reviews->decide($item->id, ReviewDecision::Remove, self::REASON, $this->reviewer), 'item');

        $this->assertTrue($raced, 'The other decision came between the read and the write.');
        $this->assertTrue(app(Members::class)->of('staff')->contains('user_id', (string) $ada->getKey()));
        $this->assertSame([], $this->logoutTokenSids($this->payroll));
        $this->assertTokenWorks($atPayroll);
        $this->assertSame([ReviewDecision::Keep, $grace], [$this->reviews->item($item->id)?->decision, $this->reviews->item($item->id)?->decidedBy]);
        $this->assertSame([[$grace, 'review_decided', (string) $ada->getKey(), null, $this->staff->id, ['review_id' => $review->id, 'item_id' => $item->id, 'decision' => 'keep'], null]], $this->rows());
    }

    public function test_after_the_deadline_deciding_is_refused_and_the_unanswered_read_as_kept(): void
    {
        $ada = $this->member('Ada');
        $bob = $this->member('Bob');
        $review = $this->reviews->start($this->staff, $this->reviewer);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 08:59:59', 'UTC'));
        $this->reviews->decide($this->itemOf($review->id, $bob)->id, ReviewDecision::Remove, self::REASON, $this->reviewer);
        $this->assertNull($this->itemOf($review->id, $ada)->decision);
        $this->assertFalse($this->reviewOf($review->id)->ended);

        $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00:00', 'UTC'));

        $this->assertTrue($this->reviewOf($review->id)->ended);
        $this->assertRefused(fn () => $this->reviews->decide($this->itemOf($review->id, $ada)->id, ReviewDecision::Remove, self::REASON, $this->reviewer), 'item', 'The review ended at 2026-12-15T09:00:00Z');
        $this->assertTrue(app(Members::class)->of('staff')->contains('user_id', (string) $ada->getKey()));
        $this->assertSame([
            [(string) $ada->getKey(), ReviewDecision::Keep, null, null],
            [(string) $bob->getKey(), ReviewDecision::Remove, $this->reviewer, '2026-12-15 08:59:59'],
        ], array_map(fn (AccessReviewItem $item) => [$item->userId, $item->decision, $item->decidedBy, $item->decidedAt?->format('Y-m-d H:i:s')], $this->reviews->items($review)));
        $this->assertSame(ReviewDecision::Keep, $this->itemOf($review->id, $ada)->decision);
    }

    public function test_nobody_decides_on_their_own_access_and_a_removal_needs_a_reason(): void
    {
        $ada = $this->member('Ada');
        $olu = User::query()->findOrFail($this->reviewer);
        app(Members::class)->add('staff', $olu->email, null, null);
        $review = $this->reviews->start($this->staff, $this->reviewer);
        DB::table('lanyard_audit_events')->delete();

        $this->assertRefused(fn () => $this->reviews->decide($this->itemOf($review->id, $olu)->id, ReviewDecision::Keep, null, $this->reviewer), 'item');
        $this->assertRefused(fn () => $this->reviews->decide($this->itemOf($review->id, $ada)->id, ReviewDecision::Remove, ' ', $this->reviewer), 'reason');
        $this->assertRefused(fn () => $this->reviews->decide($this->itemOf($review->id, $ada)->id, ReviewDecision::Remove, null, $this->reviewer), 'reason');
        $this->assertRefused(fn () => $this->reviews->decide(PHP_INT_MAX, ReviewDecision::Keep, null, $this->reviewer), 'item');

        $this->assertSame([null, null], [$this->itemOf($review->id, $olu)->decision, $this->itemOf($review->id, $ada)->decision]);
        $this->assertCount(2, app(Members::class)->of('staff'));
        $this->assertSame([], $this->rows());
    }

    public function test_a_keep_may_carry_a_reason_and_a_blank_one_is_none(): void
    {
        $ada = $this->member('Ada');
        $bob = $this->member('Bob');
        $review = $this->reviews->start($this->staff, $this->reviewer);
        DB::table('lanyard_audit_events')->delete();

        $this->reviews->decide($this->itemOf($review->id, $ada)->id, ReviewDecision::Keep, ' Still runs payroll ', $this->reviewer);
        $this->reviews->decide($this->itemOf($review->id, $bob)->id, ReviewDecision::Keep, '  ', $this->reviewer);

        $this->assertSame(['Still runs payroll', null], array_column($this->rows('review_decided'), 6));
    }

    public function test_deleting_a_person_deletes_their_items(): void
    {
        $ada = $this->member('Ada');
        $bob = $this->member('Bob');
        $review = $this->reviews->start($this->staff, $this->reviewer);

        $ada->delete();

        $this->assertSame([(string) $bob->getKey()], array_map(fn (AccessReviewItem $item) => $item->userId, $this->reviews->items($review)));
        $this->assertFalse(DB::table('lanyard_access_review_items')->where('user_id', (string) $ada->getKey())->exists());
    }

    public function test_a_removal_takes_the_persons_membership_or_assignment_before_their_item(): void
    {
        $ada = $this->member('Ada');
        app(Assignments::class)->assignGroup($this->payroll, 'staff', null, null);
        app(Assignments::class)->assignPerson($this->wiki, $ada->email, null, null);
        $inStaff = $this->itemOf($this->reviews->start($this->staff, $this->reviewer)->id, $ada);
        $atWiki = $this->itemOf($this->reviews->start($this->wiki, $this->reviewer)->id, $ada);

        $staff = $this->queriesDuring(fn () => $this->reviews->decide($inStaff->id, ReviewDecision::Remove, self::REASON, $this->reviewer));
        $wiki = $this->queriesDuring(fn () => $this->reviews->decide($atWiki->id, ReviewDecision::Remove, self::REASON, $this->reviewer));

        $this->assertTakenBefore('select * from lanyard_group_members where', 'update lanyard_access_review_items', $staff, locked: true);
        $this->assertTakenBefore('select * from lanyard_client_assignments where', 'update lanyard_access_review_items', $wiki, locked: true);
    }

    public function test_a_persons_deletion_and_a_groups_take_memberships_and_assignments_before_review_items(): void
    {
        $ada = $this->member('Ada');
        $this->member('Bob');
        app(Assignments::class)->assignPerson($this->wiki, $ada->email, null, null);
        $this->reviews->start($this->staff, $this->reviewer);
        $this->reviews->start($this->wiki, $this->reviewer);

        $forget = $this->queriesDuring(fn () => $ada->delete());
        $groupDeleted = $this->queriesDuring(fn () => app(Groups::class)->delete('staff', null));

        $this->assertTakenBefore('delete from lanyard_group_members', 'delete from lanyard_access_review_items', $forget);
        $this->assertTakenBefore('delete from lanyard_client_assignments', 'delete from lanyard_access_review_items', $forget);
        // Its reviews and their items go with the group's row (cascade).
        $this->assertTakenBefore('delete from lanyard_group_members', 'delete from lanyard_groups', $groupDeleted);
    }

    private function member(string $name): User
    {
        $person = User::fixture($name);
        app(Members::class)->add('staff', $person->email, null, null);

        return $person;
    }

    /**
     * Signed in to these apps, in a browser and IdP session of their own.
     *
     * @return list<SignIn>
     */
    private function signIn(User $user, Client ...$clients): array
    {
        $this->host()->signIn($user);

        return array_map(fn (Client $client) => $this->signInTo($client), array_values($clients));
    }

    private function reviewOf(int $id): AccessReview
    {
        $review = $this->reviews->find($id);
        $this->assertNotNull($review);

        return $review;
    }

    private function itemOf(int $reviewId, User $person): AccessReviewItem
    {
        foreach ($this->reviews->items($this->reviewOf($reviewId)) as $item) {
            if ($item->userId === (string) $person->getKey()) {
                return $item;
            }
        }

        $this->fail("{$person->email} isn't in review {$reviewId}.");
    }

    /** @param  SignIn  $signIn */
    private function assertTokenRevoked(array $signIn): void
    {
        $this->withToken($signIn['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
    }

    /** @param  SignIn  $signIn */
    private function assertTokenWorks(array $signIn): void
    {
        $this->withToken($signIn['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
    }

    /** @return list<string> the statements run, lower case, unquoted */
    private function queriesDuring(Closure $run): array
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = str_replace(['"', '`'], '', strtolower($query->sql));
        });

        $run();

        return $queries;
    }

    /**
     * The first statement starting with $first runs before the first
     * starting with $then; when locked, it takes its rows for update.
     *
     * @param  list<string>  $queries
     */
    private function assertTakenBefore(string $first, string $then, array $queries, bool $locked = false): void
    {
        $at = fn (string $start) => array_key_first(array_filter($queries, fn (string $sql) => str_starts_with($sql, $start)));

        $this->assertNotNull($at($first), "No {$first}.");
        $this->assertNotNull($at($then), "No {$then}.");
        $this->assertLessThan($at($then), $at($first), "{$first} comes before {$then}.");

        if ($locked && in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
            $this->assertStringEndsWith(' for update', $queries[$at($first)], "{$first} locks its rows.");
        }
    }

    private function assertRefused(callable $call, string $field, string $saying = ''): void
    {
        try {
            $call();
        } catch (ValidationException $refusal) {
            $this->assertSame([$field], array_keys($refusal->errors()));
            $this->assertStringContainsString($saying, $refusal->getMessage());

            return;
        }

        $this->fail("Not refused ({$field}).");
    }

    /**
     * The audit rows, oldest first, of these actions (none: every row).
     *
     * @return list<array{string|null, string, string|null, string|null, int|null, mixed, string|null}>
     */
    private function rows(string ...$actions): array
    {
        return array_values(DB::table('lanyard_audit_events')->when($actions !== [], fn ($query) => $query->whereIn('action', $actions))->orderBy('id')->get()->map(fn (object $row) => [
            $row->actor_id,
            $row->action,
            $row->user_id,
            $row->client_id,
            $row->group_id === null ? null : (int) $row->group_id,
            json_decode((string) $row->details, true),
            $row->reason,
        ])->all());
    }
}
