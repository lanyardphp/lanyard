<?php

namespace Lanyard\Access;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Events\AccessReviewChanged;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Admin\AdminRoles;
use Lanyard\Models\Client;
use Lanyard\Support\UtcDateTime;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * One-off access reviews: of one group's members, or of the people assigned
 * to one client (its groups are reviewed as groups). The people are fixed
 * at the start, each with their last sign in, and each is kept or removed
 * once, before the deadline, read on the injected clock. After it the
 * unanswered are kept: nothing sweeps them, they read as kept.
 *
 * A removal goes through Members::removeById() or
 * Assignments::unassignPersonById(), so the person is signed out of what
 * they lost as any removal signs them out (Removals), and its change carries
 * the review_id. Like the rest of the governance API this checks no role
 * (the console asks AdminRoles::allows() with Ability::RunAccessReviews
 * first); it only refuses a decision about the reviewer's own access. Each
 * start and decision dispatches AccessReviewChanged inside its transaction,
 * so the audit log's row commits with it.
 */
final readonly class AccessReviews
{
    /** How long a review is open when no deadline is given. */
    public const int DEFAULT_DAYS = 14;

    private const int CHUNK = 500;

    public function __construct(
        private DatabaseManager $db,
        private Tables $tables,
        private ClockInterface $clock,
        private Dispatcher $events,
        private Groups $groups,
        private Members $members,
        private Assignments $assignments,
    ) {}

    /**
     * Review the group's members, or the people assigned to the client, by
     * live memberships or assignments (Live), until the deadline
     * (DEFAULT_DAYS from now when none is given). Each comes with their last
     * sign in (their grant's updated_at): at the client, or for a group at
     * whichever client the group is assigned to now they signed in to last,
     * naming it; null for never.
     *
     * @param  string|null  $actorId  who started it: a person's ID, or null for an operator or the host's code
     *
     * @throws ValidationException for a deadline that isn't in the future
     */
    public function start(Group|Client $of, ?string $actorId, ?DateTimeInterface $deadline = null): AccessReview
    {
        $now = $this->now();
        $deadline = $deadline === null ? $now->add(new DateInterval('P'.self::DEFAULT_DAYS.'D')) : UtcDateTime::of($deadline);

        if ($deadline <= $now) {
            throw ValidationException::withMessages(['deadline' => 'The deadline (deadline) has to be in the future, and '.self::time($deadline).' isn\'t.']);
        }

        $live = new Live($now);
        if ($of instanceof Group) {
            $people = fn () => GroupMember::query()->where('group_id', $of->id)->tap($live);
            $clients = ClientAssignment::query()->where('group_id', $of->id)->tap($live)->select('client_id');
            [$groupId, $clientId] = [$of->id, null];
        } else {
            $people = fn () => ClientAssignment::query()->where('client_id', $of->id)->whereNotNull('user_id')->tap($live);
            $clients = [$of->id];
            [$groupId, $clientId] = [null, $of->id];
        }

        $userIds = array_map(fn (mixed $id) => (string) $id, $people()->orderBy('id')->pluck('user_id')->all());
        $lastSignIns = $this->lastSignIns($people()->select('user_id'), $clients);

        return $this->db->transaction(function () use ($groupId, $clientId, $actorId, $now, $deadline, $userIds, $lastSignIns) {
            $id = (int) $this->reviewTable()->insertGetId(['group_id' => $groupId, 'client_id' => $clientId, 'started_by' => $actorId, 'started_at' => $now, 'deadline' => $deadline]);

            foreach (array_chunk($userIds, self::CHUNK) as $chunk) {
                $this->itemTable()->insert(array_map(fn (string $userId) => [
                    'review_id' => $id,
                    'user_id' => $userId,
                    'last_sign_in_at' => $lastSignIns[$userId][0] ?? null,
                    'last_sign_in_client_id' => $lastSignIns[$userId][1] ?? null,
                ], $chunk));
            }

            $review = new AccessReview($id, $groupId, $clientId, $actorId, $now, $deadline, false);
            $this->changed(AccessReviewChanged::STARTED, $review, null, $actorId, null, ['deadline' => self::time($deadline), 'items' => count($userIds)]);

            return $review;
        });
    }

    /**
     * Keep or remove the item's person, once, before the review's deadline.
     * A removal needs a reason (one line of at most 500 characters,
     * AdminRoles::reason()), which goes into the review_decided row; a keep
     * may have one. The item is decided in one conditional update, with the
     * removal in its transaction, so of two decisions at once one is made
     * and the other refused, removing nobody. The transaction locks the
     * review's clients before it decides or reads anything, as the removal
     * alone does (Groups::withClientsLocked(), Removals), and the person's
     * membership or assignment before their item, as Access::forget() takes
     * them, so a deletion of the person at the same time waits for the
     * decision, or the decision for it.
     *
     * @param  string|null  $actorId  who decided: a person's ID, never the item's own person, or null for an operator or the host's code
     *
     * @throws ValidationException under item for an item that isn't one, decided already, one's own, or in a review past its deadline; under reason for a removal without one
     */
    public function decide(int $itemId, ReviewDecision $decision, ?string $reason, ?string $actorId): AccessReviewItem
    {
        $item = $this->item($itemId);
        $review = $item === null ? null : $this->find($item->reviewId);

        if ($item === null || $review === null) {
            throw self::refused("There's no review item {$itemId} (item).");
        }

        if ($review->ended) {
            throw self::refused('The review ended at '.self::time($review->deadline).', and its unanswered people are kept (item).');
        }

        if ($actorId !== null && $actorId === $item->userId) {
            throw self::refused('Nobody decides on their own access (item).');
        }

        $reason = $decision === ReviewDecision::Remove || trim($reason ?? '') !== '' ? AdminRoles::reason($reason ?? '') : null;
        // Read before the transaction, which locks the clients first (below).
        $group = $review->groupId === null ? null : Group::query()->find($review->groupId);
        $client = $review->clientId === null ? null : Client::query()->find($review->clientId);
        $decidedAt = $this->now();
        $decide = function () use ($item, $review, $decision, $reason, $actorId, $group, $client, $decidedAt) {
            // The person's membership or assignment before their item: the
            // order a person's deletion (Access::forget()) and a group's (its
            // reviews go with its row, after its memberships) take them in.
            if ($group !== null) {
                GroupMember::query()->where(['group_id' => $group->id, 'user_id' => $item->userId])->lockForUpdate()->first();
            }

            if ($client !== null) {
                ClientAssignment::query()->where(['client_id' => $client->id, 'user_id' => $item->userId])->lockForUpdate()->first();
            }

            $decided = $this->itemTable()->where('id', $item->id)->whereNull('decided_at')
                ->update(['decision' => $decision->value, 'decided_by' => $actorId, 'decided_at' => $decidedAt]) === 1;

            if (! $decided) {
                throw self::refused('It\'s been decided already (item).');
            }

            if ($decision === ReviewDecision::Remove && $group !== null) {
                $this->members->removeById($group, $item->userId, $actorId, ['review_id' => $review->id]);
            }

            if ($decision === ReviewDecision::Remove && $client !== null) {
                $this->assignments->unassignPersonById($client, $item->userId, $actorId, ['review_id' => $review->id]);
            }

            $this->changed(AccessReviewChanged::DECIDED, $review, $item->userId, $actorId, $reason, ['item_id' => $item->id, 'decision' => $decision->value]);

            return new AccessReviewItem($item->id, $item->reviewId, $item->userId, $item->lastSignInAt, $item->lastSignInClientId, $decision, $actorId, $decidedAt);
        };

        // The clients first, then (for a group) the group, then the person's
        // membership or assignment and their item: the order a removal alone
        // and a group's deletion take them in.
        return $group !== null ? $this->groups->withClientsLocked($group, $decide) : $this->db->transaction(function () use ($client, $decide) {
            Client::query()->lockedForUpdate($client === null ? [] : $client->id)->get();

            return $decide();
        });
    }

    public function find(int $id): ?AccessReview
    {
        $row = $this->reviewTable()->where('id', $id)->first();

        return $row instanceof stdClass ? AccessReview::fromRow($row, $this->now()) : null;
    }

    /** @return list<AccessReview> every review, newest first */
    public function all(): array
    {
        $now = $this->now();

        return array_values($this->reviewTable()->orderByDesc('id')->get()->map(fn (stdClass $row) => AccessReview::fromRow($row, $now))->all());
    }

    /** @return list<AccessReviewItem> the review's people, in the order they were fixed */
    public function items(AccessReview $review): array
    {
        return $this->readItems($this->withDeadline()->where($this->tables->name('access_review_items').'.review_id', $review->id));
    }

    public function item(int $id): ?AccessReviewItem
    {
        return $this->readItems($this->withDeadline()->where($this->tables->name('access_review_items').'.id', $id))[0] ?? null;
    }

    /**
     * Each person's latest grant at any of the clients, by user ID: when (in
     * UTC) and where. A grant's times are written in the clock's zone.
     *
     * @param  EloquentBuilder<GroupMember>|EloquentBuilder<ClientAssignment>  $people  selecting user_id
     * @param  EloquentBuilder<ClientAssignment>|list<string>  $clients  selecting client_id, or client IDs
     * @return array<string, array{DateTimeImmutable, string}>
     */
    private function lastSignIns(EloquentBuilder $people, EloquentBuilder|array $clients): array
    {
        $grants = $this->db->table($this->tables->name('grants'))->whereIn('user_id', $people)->whereIn('client_id', $clients)->whereNotNull('updated_at')
            ->orderBy('updated_at')->orderBy('client_id')->get(['user_id', 'client_id', 'updated_at']);
        $last = [];

        foreach ($grants as $grant) {
            /** @var stdClass $grant */
            $last[(string) $grant->user_id] = [UtcDateTime::of(new DateTimeImmutable((string) $grant->updated_at, $this->clock->now()->getTimezone())), (string) $grant->client_id];
        }

        return $last;
    }

    /** @return list<AccessReviewItem> */
    private function readItems(Builder $query): array
    {
        $now = $this->now();

        return array_values($query->orderBy($this->tables->name('access_review_items').'.id')->get()->map(fn (stdClass $row) => AccessReviewItem::fromRow($row, $now))->all());
    }

    /** The items, each with its review's deadline. */
    private function withDeadline(): Builder
    {
        [$items, $reviews] = [$this->tables->name('access_review_items'), $this->tables->name('access_reviews')];

        return $this->itemTable()->join($reviews, "{$reviews}.id", '=', "{$items}.review_id")->select(["{$items}.*", "{$reviews}.deadline"]);
    }

    /** @param  array<string, string|int|null>  $details */
    private function changed(string $change, AccessReview $review, ?string $userId, ?string $actorId, ?string $reason, array $details): void
    {
        $this->events->dispatch(new AccessReviewChanged($change, $review->id, $userId, $actorId, $review->clientId, $review->groupId, $reason, $details));
    }

    private static function refused(string $message): ValidationException
    {
        return ValidationException::withMessages(['item' => $message]);
    }

    private function now(): DateTimeImmutable
    {
        return UtcDateTime::now($this->clock);
    }

    /** A time as the audit row gives it: ISO 8601 in UTC, to the second. */
    private static function time(DateTimeImmutable $at): string
    {
        return $at->format('Y-m-d\TH:i:s\Z');
    }

    private function reviewTable(): Builder
    {
        return $this->db->table($this->tables->name('access_reviews'));
    }

    private function itemTable(): Builder
    {
        return $this->db->table($this->tables->name('access_review_items'));
    }
}
