<?php

namespace Lanyard\Access;

use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Collection;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Models\Client;
use Lanyard\OAuth\Revocations;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\Tables;
use stdClass;

/**
 * After a change took a path to a client away, each person it reached who
 * has signed in to the client (a grant), or holds a live token that works
 * there (Revocations::holdersAt(): an agent's sign in writes no grant), and
 * may not use it now (Access::peopleWhoMayUse()) is signed out of that
 * client alone: SecurityEvents::accessRemoved(), once per person. Called
 * inside the change's transaction, so the logout tokens go once it commits,
 * and not at all if it rolls back; the change locks the clients first
 * (lockFirst()), before anything it reads.
 *
 * A path counts whether or not it had expired, until the sweep ended it
 * (ExpiredAccess): until then nothing signed its people out, and with the
 * row gone nothing else would. A path the sweep ended reaches nobody, since
 * the sweep signed out those it reached then; its callers leave out a row
 * they removed that had ended.
 */
final readonly class Removals
{
    private const int CHUNK = 1000;

    public function __construct(private DatabaseManager $db, private Tables $tables, private Access $access, private SecurityEvents $events, private Revocations $revocations) {}

    /**
     * The client stopped admitting everyone.
     *
     * @return list<string> the user IDs signed out
     */
    public function afterClosing(Client $client): array
    {
        return $this->signOutWhoLost($client, fn (Query $people) => $people);
    }

    /**
     * These groups' assignments to the client went, or the groups did: their
     * members, by memberships the sweep hasn't ended.
     *
     * @return list<string> the user IDs signed out
     */
    public function afterUnassigning(Client $client, Group ...$groups): array
    {
        $groupIds = array_map(fn (Group $group) => $group->id, $groups);

        return $this->signOutWhoLost($client, fn (Query $people) => $people
            ->whereIn('user_id', GroupMember::query()->tap(new NotEnded)->whereIn('group_id', $groupIds)->select('user_id')));
    }

    /**
     * The person's own path to the client went: their assignment to it, or
     * their membership of a group assigned to it (removed, or ended by the
     * sweep).
     *
     * @return list<string> the user ID, when they were signed out
     */
    public function afterRemoving(Client $client, string $userId): array
    {
        return $this->signOutWhoLost($client, fn (Query $people) => $people->where('user_id', $userId));
    }

    /**
     * Lock the clients for update, in ID order, as the first statement of a
     * removal's transaction: before it reads the assignment, the membership
     * or the clients it changes. signOutWhoLost() locks its client again,
     * but by then a plain read would already have fixed the snapshot it
     * reads who lost access from on MySQL's repeatable read, and a first
     * sign in that committed in between would be missed: no tokens revoked,
     * no logout token owed.
     */
    public function lockFirst(Client ...$clients): void
    {
        if ($clients !== []) {
            Client::query()->whereIn('id', array_map(fn (Client $client) => $client->id, $clients))->orderBy('id')->lockForUpdate()->get();
        }
    }

    /**
     * A thousand people at a time, as IdpSessions::everyoneSignedOut() ends
     * sessions, so a large group doesn't come back in one result.
     *
     * @param  Closure(Query): Query  $among  narrows who the change reached, by user_id
     * @return list<string>
     */
    private function signOutWhoLost(Client $client, Closure $among): array
    {
        // Locked, so a code being redeemed or a token refreshed for the
        // client or its resource waits for this change, or this waits for it
        // (Redemptions, Refreshes) and finds its token and sid among the
        // rest. Every caller has locked it first of all (lockFirst()), so
        // this takes nothing new; it keeps a caller that didn't safe on
        // PostgreSQL at least.
        Client::query()->whereKey($client->id)->lockForUpdate()->first();
        $signedIn = fn () => $this->db->query()->fromSub($this->db->table($this->tables->name('grants'))->where('client_id', $client->id)->select('user_id')
            ->union($this->revocations->holdersAt($client)), 'signed_in');
        $signedOut = [];

        $among($signedIn())->whereNotIn('user_id', $this->access->peopleWhoMayUse($client, $signedIn()))
            ->chunkById(self::CHUNK, function (Collection $chunk) use ($client, &$signedOut) {
                foreach ($chunk as $person) {
                    /** @var stdClass $person */
                    $userId = (string) $person->user_id;
                    $this->events->accessRemoved($userId, $client);
                    $signedOut[] = $userId;
                }
            }, 'user_id');

        return $signedOut;
    }
}
