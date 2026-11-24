<?php

namespace Lanyard\Access;

use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Collection;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Clients\Clients;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;
use Lanyard\OAuth\Revocations;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * "Apply now" for a raised minimum level: a
 * new minimum otherwise holds from each person's next authorization, so
 * this signs those it holds out of each client they have signed in to (a
 * grant) or hold a live token that works at (Revocations::holdersAt(): an
 * agent's sign in writes no grant), through SecurityEvents::minimumRaised():
 * their tokens there revoked, one logout token for each of their live IdP
 * sessions there, and the IdP sessions kept, so each comes back through the
 * minimum. Everyone it holds, whatever their session's level, which the IdP
 * can only judge inside a request. The codes it holds that nobody has
 * redeemed yet are revoked with them, a client's minimum taking the codes
 * for its resources too. The token endpoint also refuses a code issued
 * below a minimum that holds now (Redemptions), which covers a code issued
 * while this runs, before the minimum commits.
 *
 * Each client is locked for update before anyone is read or signed out of
 * it, as a removal locks it (Removals): a code being redeemed or a token
 * refreshed there under way commits first and its tokens go with the rest,
 * or waits and finds them revoked. Unlocked, PostgreSQL's update doesn't
 * see the tokens a refresh stores after the update began, and they stay
 * live. One transaction for each client, inside the caller's if it has one,
 * where the logout tokens go once it commits; a caller whose transaction
 * reads anything first locks the client before that (Clients::lockForUpdate(),
 * lanyard:client-settings). A group's minimum is applied after it commits
 * (lanyard:group), so each client is locked only for its own sign outs.
 */
final readonly class RaisedMinimums
{
    private const int CHUNK = 1000;

    public function __construct(private DatabaseManager $db, private Tables $tables, private SecurityEvents $events, private ClockInterface $clock, private Revocations $revocations) {}

    /**
     * The client's own minimum: everyone signed in to it.
     *
     * @return array<string, int> how many were signed out of each client, by client ID
     */
    public function applyAt(Client $client): array
    {
        $this->revocations->codes(AuthCode::query()->where(fn (Builder $codes) => $codes->where('client_id', $client->id)
            ->orWhereIn('resource', $this->db->table($this->tables->name('client_resources'))->where('client_id', $client->id)->select('resource'))));

        return $this->signOut([$client], fn (Query $people) => $people);
    }

    /**
     * A group's minimum, which holds its live members on every client: each of
     * them, at every client they have signed in to.
     *
     * Not inside a transaction of the caller's: each client's lock is held
     * until it commits, so every client would stay locked, and every sign
     * in and refresh wait, for the whole run.
     *
     * @return array<string, int> how many were signed out of each client, by client ID
     */
    public function applyToMembersOf(Group $group): array
    {
        $members = GroupMember::query()->tap(new Live($this->clock->now()))->where('group_id', $group->id)->select('user_id');
        $this->revocations->codes(AuthCode::query()->whereIn('user_id', $members));

        return $this->signOut(Client::query()->lazyById(), fn (Query $people) => $people->whereIn('user_id', $members));
    }

    /**
     * The provider's minimum (lanyard.minimum_acr): everyone, at every
     * client they have signed in to.
     *
     * Not inside a transaction of the caller's: each client's lock is held
     * until it commits, so every client would stay locked, and every sign
     * in and refresh wait, for the whole run.
     *
     * @return array<string, int> how many were signed out of each client, by client ID
     */
    public function applyEverywhere(): array
    {
        $this->revocations->codes(AuthCode::query());

        return $this->signOut(Client::query()->lazyById(), fn (Query $people) => $people);
    }

    /**
     * Client by client, each locked first in a transaction of its own, a
     * thousand people at a time, as Removals reads them.
     *
     * @param  iterable<Client>  $clients
     * @param  Closure(Query): Query  $among  narrows who the minimum holds, by user_id
     * @return array<string, int>
     */
    private function signOut(iterable $clients, Closure $among): array
    {
        $signedOut = [];

        foreach ($clients as $client) {
            $this->db->transaction(function () use ($client, $among, &$signedOut) {
                Clients::lockForUpdate($client->id);
                $signedIn = $this->db->table($this->tables->name('grants'))->where('client_id', $client->id)->select('user_id')->union($this->revocations->holdersAt($client));

                $among($this->db->query()->fromSub($signedIn, 'signed_in'))->chunkById(self::CHUNK, function (Collection $chunk) use ($client, &$signedOut) {
                    foreach ($chunk as $person) {
                        /** @var stdClass $person */
                        $this->events->minimumRaised((string) $person->user_id, $client);
                        $signedOut[$client->id] = ($signedOut[$client->id] ?? 0) + 1;
                    }
                }, 'user_id');
            });
        }

        return $signedOut;
    }
}
