<?php

namespace Lanyard\Access;

use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Models\Client;
use Lanyard\Support\UtcDateTime;
use Psr\Clock\ClockInterface;

/**
 * The sweep's part in access (lanyard:sweep, every minute): each membership
 * and assignment whose expiry has come and that nothing has ended yet is
 * ended, and those who could use a client only through it are signed out
 * of that client (Removals), the row and its sign-outs in one transaction.
 * The row stays, with its expiry, for access reviews.
 *
 * ended_at is what makes it safe to run twice or to kill part way:
 * accessRemoved() records an event on every call, so a row is acted on
 * only by the run that ends it, and a row whose transaction never committed
 * is still there for the next run.
 *
 * @internal
 */
final readonly class ExpiredAccess
{
    public function __construct(private DatabaseManager $db, private Groups $groups, private Removals $removals, private ClockInterface $clock) {}

    public function end(): void
    {
        $now = $this->clock->now();

        GroupMember::query()->tap($this->due($now))->with('group')->lazyById()
            ->each(fn (GroupMember $membership) => $this->endMembership($membership, $now));

        ClientAssignment::query()->tap($this->due($now))->with(['client', 'group'])->lazyById()
            ->each(fn (ClientAssignment $assignment) => $this->endAssignment($assignment, $now));
    }

    private function endMembership(GroupMember $membership, DateTimeInterface $now): void
    {
        $this->groups->withClientsLocked($membership->group, function (Collection $clients) use ($membership, $now) {
            if (! $this->claim($membership, $now)) {
                return;
            }

            foreach ($clients as $client) {
                $this->removals->afterRemoving($client, $membership->user_id);
            }
        });
    }

    private function endAssignment(ClientAssignment $assignment, DateTimeInterface $now): void
    {
        $this->db->transaction(function () use ($assignment, $now) {
            Client::query()->lockedForUpdate($assignment->client->id)->get();

            if (! $this->claim($assignment, $now)) {
                return;
            }

            if ($assignment->group === null) {
                $this->removals->afterRemoving($assignment->client, (string) $assignment->user_id);

                return;
            }

            $this->removals->afterUnassigning($assignment->client, $assignment->group);
        });
    }

    /**
     * Ended now, unless another run ended it since it was read, or someone
     * gave it a new expiry: one statement, so of two runs at once only one
     * acts on the row.
     */
    private function claim(GroupMember|ClientAssignment $row, DateTimeInterface $now): bool
    {
        return $row->newQuery()->whereKey($row->getKey())->tap($this->due($now))->update(['ended_at' => UtcDateTime::of($now)]) === 1;
    }

    /** @return Closure(Builder): void for tap(): the rows whose expiry has come that nothing has ended */
    private function due(DateTimeInterface $now): Closure
    {
        return function (Builder $query) use ($now) {
            $query->tap(new NotEnded)->where('expires_at', '<=', UtcDateTime::of($now));
        };
    }
}
