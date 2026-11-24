<?php

namespace Lanyard\OAuth;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Lanyard\Access\Access;
use Lanyard\Assurance\AcrLevels;
use Lanyard\Assurance\Minimums;
use Lanyard\Clients\Resources;
use Lanyard\Contracts\Assurance;
use Lanyard\Contracts\People;
use Lanyard\Events\RefreshTokenReused;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\Sessions\IdpSessions;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Clock\ClockInterface;

/**
 * Every refresh (RefreshTokenGrant). A refresh token works once: the
 * refresh that uses it marks it used, and a second use, by the client or by
 * whoever took the token from it, revokes its chain (RFC 9700 4.14.2). It
 * works only while the IdP session it was issued in lives, which asks the
 * host, so the host's idle and absolute limits apply; asking is no activity
 * on the host's session. A session that has ended revokes the chain too,
 * and so does a person who may no longer use the client (Access) or whose
 * chain was issued below a minimum level they're held to there today
 * (Minimums): a refresh can't step up. For a chain bound to a
 * resource, the same goes at the client that owns it. Each refusal answers
 * invalid_grant.
 */
final readonly class Refreshes
{
    public function __construct(
        private DatabaseManager $db,
        private IdpSessions $sessions,
        private Revocations $revocations,
        private RefreshTokens $tokens,
        private Dispatcher $events,
        private ClockInterface $clock,
        private People $people,
        private Access $access,
        private Minimums $minimums,
        private Assurance $assurance,
        private Resources $resources,
    ) {}

    /**
     * Refresh in one transaction, so marking the token used and storing the
     * tokens that replace it commit together: a second refresh with the same
     * token waits on the row the first marked, then finds it used, and the
     * chain it revokes holds the first one's tokens. Without a grace period:
     * of two at once, one wins and the other is a reuse.
     *
     * @template T
     *
     * @param  Closure(): T  $refresh
     * @return T
     *
     * @throws OAuthServerException
     */
    public function refresh(Closure $refresh): mixed
    {
        try {
            return $this->db->transaction($refresh);
        } catch (RefusedChain $refusal) {
            $this->revocations->ofChain($refusal->token->chain_id);

            if ($refusal->reused) {
                $this->events->dispatch(new RefreshTokenReused($refusal->token->client_id, $refusal->token->user_id, $refusal->token->chain_id, $refusal->token->idp_session_id));
            }

            throw OAuthServerException::invalidRefreshToken($refusal->getMessage());
        }
    }

    /**
     * The stored token the client sent, now marked used, in refresh()'s
     * transaction: issued to this client, unexpired by Laravel's clock
     * (whatever the sweep has reached), never used before, unrevoked, its
     * IdP session live, and its person still held to no more than it.
     *
     * @throws OAuthServerException|RefusedChain
     */
    public function use(string $token, string $clientId): RefreshToken
    {
        // The resource's client found first, unlocked: a chain's resource
        // never changes, and the owner is checked again under the lock.
        $id = $this->tokens->idFrom($token);
        $tokens = RefreshToken::query()->whereKey($id ?? '')->where('client_id', $clientId);
        $resource = $id === null ? null : $tokens->clone()->value('resource');
        $ownerId = is_string($resource) ? $this->resources->owner($resource)?->id : null;
        // Read with a shared lock, the resource's client with it in the one
        // statement, in ID order, as Redemptions and a removal lock several:
        // a removal's lock on either (Removals) waits for this and makes
        // this wait for it, so either the removal commits first and the
        // access is gone, or this refresh does and the removal revokes its
        // tokens with the rest. Taken before the token's row, in the order a
        // removal takes the two.
        $locked = Client::query()->notRevoked()->whereIn('id', $ownerId === null ? [$clientId] : [$clientId, $ownerId])->orderBy('id')->sharedLock()->get()->keyBy('id');
        $client = $locked->get($clientId) ?? throw OAuthServerException::invalidRefreshToken('The client this refresh token was issued to is revoked.');
        $owner = is_string($resource) && $ownerId !== null ? $this->resources->ownedBy($resource, $locked->get($ownerId)) : null;
        // Locked, so a revocation of its chain that committed while this
        // waited on the client is seen here, whatever snapshot the
        // transaction began with (MySQL's repeatable read).
        $stored = $id === null ? null : $tokens->lockForUpdate()->first();

        if ($stored === null) {
            throw OAuthServerException::invalidRefreshToken('The refresh token isn\'t one this client was issued.');
        }

        if ($stored->expires_at <= $this->clock->now()) {
            throw OAuthServerException::invalidRefreshToken('The refresh token has expired.');
        }

        if (! $this->markUsed($stored)) {
            throw RefusedChain::reused($stored);
        }

        if ($stored->revoked) {
            throw OAuthServerException::invalidRefreshToken('The refresh token has been revoked.');
        }

        if (! $this->sessions->isLive((string) $stored->idp_session_id)) {
            throw RefusedChain::sessionEnded($stored);
        }

        $this->refuseUnlessStillHeld($stored, $client, $owner);

        return $stored;
    }

    /**
     * Whatever changed since the sign in the chain began, without waiting
     * for the sweep: the person is gone or may no longer use the client, or
     * a minimum level there (the provider's, the client's, a group's) is now
     * above the level the session met when the chain began
     * (RefreshTokens::levelOf()); for a chain bound to a
     * resource, at the client that owns it too, which a chain whose
     * resource has no client any more can't be held to. A minimum the host
     * doesn't declare meets nothing, so it refuses too.
     *
     * @throws RefusedChain
     */
    private function refuseUnlessStillHeld(RefreshToken $token, Client $client, ?Client $owner): void
    {
        if ($this->people->find($token->user_id) === null || ! $this->access->mayUse($token->user_id, $client)) {
            throw RefusedChain::accessLost($token);
        }

        if ($token->resource !== null && ($owner === null || ! $this->access->mayUse($token->user_id, $owner))) {
            throw RefusedChain::resourceLost($token);
        }

        $levels = AcrLevels::of($this->assurance);
        $level = $this->tokens->levelOf($token);

        foreach ($this->minimums->of($client, $token->user_id, $owner) as $acr) {
            if (! is_string($acr) || ! $levels->meets($level, $acr)) {
                throw RefusedChain::belowMinimum($token);
            }
        }
    }

    /** Whether this refresh is the one that used the token: the update only finds it unused once. */
    private function markUsed(RefreshToken $token): bool
    {
        return RefreshToken::query()->whereKey($token->id)->whereNull('used_at')->update(['used_at' => $this->clock->now()]) === 1;
    }
}
