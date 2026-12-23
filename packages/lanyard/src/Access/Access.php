<?php

namespace Lanyard\Access;

use DateTimeInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Lanyard\Access\Models\AccessRequest;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Models\Client;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;

/**
 * Who may use which client now, answered here for every check that asks.
 * Access is a client open to everyone, a live assignment to the person, or
 * a live assignment of a group they're a live member of; live means not
 * ended by the sweep, and no expiry or one after the clock's now (Live).
 */
final readonly class Access
{
    public function __construct(private DatabaseManager $db, private Tables $tables, private ClockInterface $clock) {}

    public function mayUse(string $userId, Client $client): bool
    {
        return $this->isOpenToEveryone($client)
            || $this->assignmentsTo($userId, $this->clock->now())->where('client_id', $client->id)->exists();
    }

    /**
     * Whether anyone at all may use the client, an account made tomorrow
     * included: a new account has no group or assignment yet. The directory
     * invites an address without an account only then.
     */
    public function isOpenToEveryone(Client $client): bool
    {
        return $client->access === ClientAccess::Everyone;
    }

    /**
     * The clients the person may use now, to narrow or read. A revoked one
     * isn't a client any more (Client::notRevoked()).
     *
     * @return Builder<Client>
     */
    public function clientsUsableBy(string $userId): Builder
    {
        return Client::query()->notRevoked()->where(fn (Builder $query) => $query
            ->where('access', ClientAccess::Everyone)
            ->orWhereIn('id', $this->assignmentsTo($userId, $this->clock->now())->select('client_id')));
    }

    /**
     * The user IDs of the people who may use the client now, for a whereIn,
     * among those who have signed in to it (its grants), or among those
     * $among selects by user_id: anyone may use a client open to everyone,
     * and no table lists anyone. Every caller asks about people the client
     * knows: a directory lookup, the grant holders a removal signs out, and
     * those holding an agent's token that works there (Removals).
     */
    public function peopleWhoMayUse(Client $client, ?Query $among = null): Query
    {
        $signedIn = $among ?? $this->db->table($this->tables->name('grants'))->where('client_id', $client->id)->select('user_id');

        if ($this->isOpenToEveryone($client)) {
            return $signedIn;
        }

        $live = new Live($this->clock->now());
        $assigned = fn (string $column) => ClientAssignment::query()->where('client_id', $client->id)->tap($live)->select($column);

        return $signedIn->where(fn (Query $query) => $query
            ->whereIn('user_id', $assigned('user_id'))
            ->orWhereIn('user_id', GroupMember::query()->tap($live)->whereIn('group_id', $assigned('group_id'))->select('user_id')));
    }

    /**
     * Whether anyone at all may use the client now: it's open to everyone,
     * or a person is assigned to it, or a group with a member is. The
     * commands warn while nobody may.
     */
    public function anyoneMayUse(Client $client): bool
    {
        if ($this->isOpenToEveryone($client)) {
            return true;
        }

        $live = new Live($this->clock->now());
        $assignments = fn () => ClientAssignment::query()->where('client_id', $client->id)->tap($live);

        return $assignments()->whereNotNull('user_id')->exists()
            || GroupMember::query()->tap($live)->whereIn('group_id', $assignments()->select('group_id'))->exists();
    }

    /**
     * The minimum level of each of the person's live groups that has one, by
     * group name: AuthorizeController::requirement() holds every sign in to
     * the strictest (on every client).
     *
     * @return array<string, string>
     */
    public function groupMinimums(string $userId): array
    {
        return Group::query()
            ->whereNotNull('min_acr')
            ->whereIn('id', GroupMember::query()->tap(new Live($this->clock->now()))->where('user_id', $userId)->select('group_id'))
            ->orderBy('name')
            ->pluck('min_acr', 'name')
            ->all();
    }

    /**
     * The person is gone, and so are their memberships, the assignments to
     * them, their requests and their place in access reviews. Whom they
     * added, asked for, approved or reviewed keeps their ID. Called inside
     * Subjects::forget()'s transaction. The memberships and assignments go
     * before the review items, the order an access review's removal
     * (AccessReviews::decide()) and a group's deletion (its reviews go with
     * its row) take them in, so neither waits on this holding what it needs.
     */
    public function forget(string $userId): void
    {
        GroupMember::query()->where('user_id', $userId)->delete();
        ClientAssignment::query()->where('user_id', $userId)->delete();
        AccessRequest::query()->where('user_id', $userId)->delete();
        $this->db->table($this->tables->name('access_review_items'))->where('user_id', $userId)->delete();
    }

    /** @return Builder<ClientAssignment> the live assignments to the person, or to a group they're a live member of */
    private function assignmentsTo(string $userId, DateTimeInterface $now): Builder
    {
        $live = new Live($now);

        return ClientAssignment::query()->tap($live)->where(fn (Builder $query) => $query
            ->where('user_id', $userId)
            ->orWhereIn('group_id', GroupMember::query()->tap($live)->where('user_id', $userId)->select('group_id')));
    }
}
