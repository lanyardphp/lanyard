<?php

namespace Lanyard\OAuth;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\DatabaseManager;
use Lanyard\Access\Access;
use Lanyard\Assurance\AcrLevels;
use Lanyard\Assurance\Minimums;
use Lanyard\Clients\Resources;
use Lanyard\Contracts\Assurance;
use Lanyard\Contracts\People;
use Lanyard\Models\Client;
use Lanyard\Sessions\IdpSessions;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * Every authorization code redemption, with openid or without, once league
 * has stored what it gives: it holds only while the IdP session the code
 * was issued in lives, for a user and a client that are still there, while
 * the user may still use the client (Access), and, for a code bound to a
 * resource, the client that owns it, and while the level the code was
 * issued at still meets every minimum that holds the user there (Minimums),
 * as a refresh is held to them: a minimum raised after the code was issued,
 * "apply now" or not, refuses it. A refusal revokes everything stored from
 * the code (Revocations) and answers invalid_grant.
 */
final readonly class Redemptions
{
    public function __construct(
        private DatabaseManager $db,
        private IdpSessions $sessions,
        private People $people,
        private Access $access,
        private Revocations $revocations,
        private AuthCodes $codes,
        private Resources $resources,
        private Minimums $minimums,
        private Assurance $assurance,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(Authenticatable, Client): T  $signIn  what the redemption records while the client is locked (IdTokens: the grant and the sid)
     * @return T what $signIn returned
     *
     * @throws OAuthServerException
     */
    public function redeem(string $codeId, AccessTokenEntityInterface $accessToken, string $session, Closure $signIn): mixed
    {
        try {
            return $this->check($accessToken, $session, $this->codes->resourceOf($codeId), $this->codes->levelOf($codeId), $signIn);
        } catch (OAuthServerException $refusal) {
            $this->revocations->ofCode($codeId);

            throw $refusal;
        }
    }

    /**
     * @template T
     *
     * @param  Closure(Authenticatable, Client): T  $signIn
     * @return T
     *
     * @throws OAuthServerException
     */
    private function check(AccessTokenEntityInterface $accessToken, string $session, ?string $resource, string $level, Closure $signIn): mixed
    {
        // A code redeemed after its IdP session ended gets nothing: no client
        // may hold a session the back-channel logout has already gone past.
        $this->refuseUnlessLive($session);

        $user = $this->people->find((string) $accessToken->getUserIdentifier()) ?? self::refuse('The user this code was issued for is gone.');
        $clientId = $accessToken->getClient()->getIdentifier();
        // Found before the transaction, so it reads nothing before the locks.
        $ownerId = $resource === null ? null : $this->resources->owner($resource)->id ?? self::refuse('The resource this code was issued for has no client any more.');

        $signedIn = $this->db->transaction(function () use ($clientId, $ownerId, $user, $resource, $level, $signIn) {
            // Read with a shared lock, which a removal's lock on the client
            // (Removals) waits for and makes this wait for: either the
            // removal commits first and the access is gone, or this sign in
            // does and the removal signs it out with the rest. The
            // resource's client the same way, in the one statement, in ID
            // order, as a removal locks several. Nothing is read in the
            // transaction before them, so MySQL's repeatable read takes its
            // snapshot after them.
            $locked = Client::query()->notRevoked()->whereIn('id', $ownerId === null ? [$clientId] : [$clientId, $ownerId])->orderBy('id')->sharedLock()->get()->keyBy('id');
            $client = $locked->get($clientId) ?? self::refuse('The client this code was issued to is revoked.');
            $owner = $resource === null ? null : $this->resources->ownedBy($resource, $locked->get($ownerId)) ?? self::refuse('The resource this code was issued for has no client any more.');
            $userId = (string) $user->getAuthIdentifier();

            // A code lives ten minutes, and access can go meanwhile.
            if (! $this->access->mayUse($userId, $client)) {
                self::refuse('The user this code was issued for may no longer use this client.');
            }

            if ($owner !== null && ! $this->access->mayUse($userId, $owner)) {
                self::refuse('The user this code was issued for may no longer use the client the resource belongs to.');
            }

            // Read under the locks, so a minimum raised and applied now
            // (RaisedMinimums) that committed while this waited holds here.
            $levels = AcrLevels::of($this->assurance);

            foreach ($this->minimums->of($client, $userId, $owner) as $acr) {
                if (! is_string($acr) || ! $levels->meets($level, $acr)) {
                    self::refuse('The code was issued below a minimum level that now holds the user here.');
                }
            }

            return $signIn($user, $client);
        });

        // Again, now the sign in is recorded: a session that ended in between
        // may have read its clients before this one was among them.
        $this->refuseUnlessLive($session);

        return $signedIn;
    }

    /** @throws OAuthServerException */
    private function refuseUnlessLive(string $session): void
    {
        if (! $this->sessions->isLive($session)) {
            self::refuse('The session this code was issued in has ended.');
        }
    }

    /** @throws OAuthServerException */
    private static function refuse(string $reason): never
    {
        throw OAuthServerException::invalidGrant($reason);
    }
}
