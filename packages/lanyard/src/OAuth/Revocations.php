<?php

namespace Lanyard\OAuth;

use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Collection;
use Lanyard\Models\AccessToken;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;

/**
 * Every revocation of codes, access tokens and refresh tokens. A refresh
 * token goes with what its access token goes with: its IdP session, its
 * person at its client, its code, and with its chain, the tokens rotated
 * from the same sign in. Only a single token goes alone. A token bound to a
 * client's resource (an agent's) works at that client too, so it goes with
 * the person there as well (ofPersonAt(), holdersAt()).
 */
final readonly class Revocations
{
    public function __construct(private DatabaseManager $db, private Tables $tables, private ClockInterface $clock) {}

    /**
     * The codes the query selects that nothing revoked yet.
     *
     * @param  Builder<AuthCode>  $codes
     * @return int how many this revoked: 0 when another revocation came first
     */
    public function codes(Builder $codes): int
    {
        return $this->revoke($codes->where('revoked', false));
    }

    /**
     * The tokens issued in these IdP sessions.
     *
     * @param  Collection<int, string>  $sessionIds
     */
    public function ofSessions(Collection $sessionIds): void
    {
        $this->revoke(AccessToken::query()->whereIn('idp_session_id', $sessionIds));
        $this->revoke(RefreshToken::query()->whereIn('idp_session_id', $sessionIds));
    }

    /**
     * The person's tokens that work at the client, chains whole: those
     * issued to it, and those bound to one of its resources at whichever
     * client (an agent's), every token of whose chain carries the resource.
     */
    public function ofPersonAt(string $userId, Client $client): void
    {
        $this->revoke(AccessToken::query()->where('user_id', $userId)->where($this->workingAt($client)));
        $this->revoke(RefreshToken::query()->where('user_id', $userId)->where($this->workingAt($client)));
    }

    /**
     * Who holds a live token that ofPersonAt() would revoke, by user ID: an
     * agent's sign in writes no grant (Redemptions), so a removal or "apply
     * now" that starts from the client's grants (Removals, RaisedMinimums)
     * takes these people too.
     */
    public function holdersAt(Client $client): Query
    {
        $now = $this->clock->now();
        $live = fn (Builder $tokens) => $tokens->whereNotNull('user_id')->tap(new LiveToken($now))->where($this->workingAt($client))->select('user_id')->toBase();

        return $live(AccessToken::query())->union($live(RefreshToken::query()));
    }

    /** Every code and token of the person's issued to the client, chains whole, the client locked first (lockingClients()): they took it back (YourAgents::withdraw()). */
    public function ofAgent(string $userId, Client $client): void
    {
        $this->lockingClients([$client->id], function () use ($userId, $client) {
            $this->codes(AuthCode::query()->where(['user_id' => $userId, 'client_id' => $client->id]));
            $this->revoke(AccessToken::query()->where(['user_id' => $userId, 'client_id' => $client->id]));
            $this->revoke(RefreshToken::query()->where(['user_id' => $userId, 'client_id' => $client->id]));
        });
    }

    /** Every code and token of the person's, at every client, chains whole (a received signal's sign-out everywhere). */
    public function ofPerson(string $userId): void
    {
        $this->codes(AuthCode::query()->where('user_id', $userId));
        $this->revoke(AccessToken::query()->where('user_id', $userId));
        $this->revoke(RefreshToken::query()->where('user_id', $userId));
    }

    /**
     * The tokens redeemed from the code, and the chain of the refresh token
     * league stored with its access token: everything refreshed from it
     * since (RFC 6749 4.1.2).
     */
    public function ofCode(string $codeId): void
    {
        $accessTokens = AccessToken::query()->where('auth_code_id', $codeId);

        // Plucked first: MySQL can't update a table it selects from.
        $this->ofChains(RefreshToken::query()->whereIn('access_token_id', $accessTokens->clone()->select('id'))->pluck('chain_id'));
        $this->revoke($accessTokens);
    }

    /** Every refresh token of the chain, used or not, and the access token each was issued with. */
    public function ofChain(string $chainId): void
    {
        $this->ofChains([$chainId]);
    }

    /**
     * Every code and token bound to these resources, chains whole (each
     * token of a chain carries its resource), once their client no longer
     * owns them: none comes back to life when a client owns one again. The
     * caller holds that client's lock (Resources::set()).
     *
     * @param  list<string>  $resources
     */
    public function ofResources(array $resources): void
    {
        $this->codes(AuthCode::query()->whereIn('resource', $resources));
        $this->revoke(AccessToken::query()->whereIn('resource', $resources));
        $this->revoke(RefreshToken::query()->whereIn('resource', $resources));
    }

    /**
     * Every code and token that works at the client, chains whole: anyone's
     * issued to it, its own, and those bound to one of its resources at
     * whichever client (an agent's). It was retired (Clients::retire()),
     * which holds its lock.
     */
    public function allAt(Client $client): void
    {
        $workingAt = $this->workingAt($client);

        $this->codes(AuthCode::query()->where($workingAt));
        $this->revoke(AccessToken::query()->where($workingAt));
        $this->revoke(RefreshToken::query()->where($workingAt));
    }

    /** The client's refresh tokens, once it may no longer refresh: none comes back to life if it may again. */
    public function refreshTokensAt(Client $client): void
    {
        $this->revoke(RefreshToken::query()->where('client_id', $client->id));
    }

    /**
     * The client's own access tokens (client credentials: no person), once
     * the registration they were minted under no longer holds
     * (Clients::register()): none comes back to life if it holds again.
     */
    public function clientTokensAt(Client $client): void
    {
        $this->revoke(AccessToken::query()->where('client_id', $client->id)->whereNull('user_id'));
    }

    /**
     * The chain of the client's refresh token with this ID; nothing when the
     * token is another client's (RevocationController). The client is locked
     * first, as a removal locks it (Removals): a refresh of the chain under
     * way holds it shared (Refreshes), so it commits before the chain is
     * read and the tokens it stored go too, and one that comes after reads
     * its token, locked, already revoked.
     */
    public function chainAt(Client $client, string $refreshTokenId): void
    {
        $this->db->transaction(function () use ($client, $refreshTokenId) {
            Client::query()->lockedForUpdate($client->id)->get();
            $this->ofChains(RefreshToken::query()->whereKey($refreshTokenId)->where('client_id', $client->id)->pluck('chain_id'));
        });
    }

    /** The client's access token with this ID, alone; nothing when it's another client's (RevocationController). */
    public function accessTokenAt(Client $client, string $tokenId): void
    {
        $this->revoke(AccessToken::query()->whereKey($tokenId)->where('client_id', $client->id));
    }

    public function accessToken(string $tokenId): void
    {
        $this->revoke(AccessToken::query()->whereKey($tokenId));
    }

    public function refreshToken(string $tokenId): void
    {
        $this->revoke(RefreshToken::query()->whereKey($tokenId));
    }

    /**
     * The chains' clients locked first (lockingClients()): a reuse, a code
     * redeemed again and chainAt() all come here.
     *
     * @param  Collection<int, string>|list<string>  $chainIds
     */
    private function ofChains(Collection|array $chainIds): void
    {
        $refreshTokens = RefreshToken::query()->whereIn('chain_id', $chainIds);

        $this->lockingClients($refreshTokens->clone()->select('client_id'), function () use ($refreshTokens) {
            $this->revoke(AccessToken::query()->whereIn('id', $refreshTokens->clone()->select('access_token_id')));
            $this->revoke($refreshTokens);
        });
    }

    /**
     * Revoke in a transaction that locks the clients first, in ID order, as
     * a removal locks its client (Removals): a refresh under way holds its
     * client shared (Refreshes), so it commits before anything is revoked
     * and the tokens it stored go too, and one that comes after waits, then
     * reads its token revoked. Unlocked, PostgreSQL's update doesn't see the
     * tokens a refresh stores after the update began, and they stay live.
     *
     * @param  Builder<RefreshToken>|list<string>  $clientIds
     * @param  Closure(): void  $revoke
     */
    private function lockingClients(Builder|array $clientIds, Closure $revoke): void
    {
        $this->db->transaction(function () use ($clientIds, $revoke) {
            Client::query()->lockedForUpdate($clientIds)->get();
            $revoke();
        });
    }

    /**
     * Its resources read first: a subquery in the OR keeps PostgreSQL and
     * MySQL from using the client_id and resource indexes, so every token
     * would be read, while a removal holds the client locked (Removals).
     *
     * @return Closure(Builder<AccessToken>|Builder<AuthCode>|Builder<RefreshToken>): void for where(): issued to the client, or bound to one of its resources
     */
    private function workingAt(Client $client): Closure
    {
        $resources = $this->db->table($this->tables->name('client_resources'))->where('client_id', $client->id)->pluck('resource')->all();

        return function (Builder $tokens) use ($client, $resources) {
            $tokens->where('client_id', $client->id)->orWhereIn('resource', $resources);
        };
    }

    /** @param  Builder<AccessToken>|Builder<AuthCode>|Builder<RefreshToken>  $tokens */
    private function revoke(Builder $tokens): int
    {
        return $tokens->update(['revoked' => true]);
    }
}
