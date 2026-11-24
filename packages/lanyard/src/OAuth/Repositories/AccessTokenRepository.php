<?php

namespace Lanyard\OAuth\Repositories;

use DateInterval;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Lanyard\Clients\Resources;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\OAuth\AuthCodes;
use Lanyard\OAuth\OpaqueAccessToken;
use Lanyard\OAuth\Psr7;
use Lanyard\OAuth\RefreshTokenGrant;
use Lanyard\OAuth\RefreshTokens;
use Lanyard\OAuth\Revocations;
use Lanyard\Security\Secrets;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use Psr\Clock\ClockInterface;

/**
 * Access tokens, each redeemed from a code only for what the stored code was
 * issued for, tied to that code and to the IdP session the code was issued
 * in from the moment it's stored, and carrying the code's claims request for
 * userinfo: it's revoked when the session ends or the code is redeemed
 * again (AuthCodeRepository). It's bound to the code's resource, which a
 * token request may name again but not change (RFC 8707 2.2). One from a
 * refresh carries on the refresh token's session, claims request and
 * resource, which the refresh may name again but not change: with one
 * resource per request, narrowing leaves only that one. A client
 * credentials token has none of these: it's stored only while the client is
 * registered as it authenticated (stillAsAuthenticated()), and revoked when
 * a registration takes its secret, grant or a scope away (Clients::register()).
 *
 * Each expires a time to live after it's stored by Laravel's clock, which
 * BearerToken checks it by, as ID and logout tokens are dated: league dates
 * the token it hands out by the system's, which a host's clock in tests
 * (travel(), a test clock) doesn't move.
 */
final readonly class AccessTokenRepository implements AccessTokenRepositoryInterface
{
    public function __construct(private Request $request, private Secrets $secrets, private AuthCodes $codes, private ClockInterface $clock, private DateInterval $timeToLive, private Revocations $revocations, private RefreshTokens $refreshTokens, private DatabaseManager $db) {}

    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): AccessTokenEntityInterface
    {
        $token = new OpaqueAccessToken($this->secrets);
        $token->setClient($clientEntity);

        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }

        if ($userIdentifier !== null && $userIdentifier !== '') {
            $token->setUserIdentifier($userIdentifier);
        }

        return $token;
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $refreshing = $this->request->attributes->get(RefreshTokenGrant::REFRESHING);
        $requested = Resources::requested($this->request, inBody: true);

        if ($refreshing instanceof RefreshToken) {
            if ($requested !== [] && $requested !== [$refreshing->resource]) {
                throw self::invalidTarget('A refresh keeps the resource its sign in named: name that one again, or leave resource out.');
            }

            $this->store($accessTokenEntity, [
                'idp_session_id' => $refreshing->idp_session_id,
                'claims_request' => $this->refreshTokens->contextOf($refreshing)['claims']->toArray(),
                'resource' => $refreshing->resource,
            ]);

            return;
        }

        $codeId = $this->request->attributes->get(AuthCodeRepository::REDEEMING);

        if (! is_string($codeId)) {
            if ($requested !== [] && $this->request->request->get('grant_type') === 'client_credentials') {
                throw self::invalidTarget('A client\'s own token is for this provider only: leave resource out.');
            }

            $this->db->transaction(function () use ($accessTokenEntity) {
                $this->store($accessTokenEntity, []);
                $this->stillAsAuthenticated($accessTokenEntity);
            });

            return;
        }

        if (! $this->codes->wasIssuedFor($codeId, $accessTokenEntity)) {
            throw OAuthServerException::invalidGrant('Cannot validate the provided authorization code');
        }

        $resource = $this->codes->resourceOf($codeId);

        if ($requested !== [] && $requested !== [$resource]) {
            throw self::invalidTarget('The resource has to be the one the authorization request named, or be left out.');
        }

        $context = $this->codes->context($codeId);

        $this->store($accessTokenEntity, [
            'auth_code_id' => $codeId,
            'idp_session_id' => $context['session'],
            'claims_request' => $context['claims']->toArray(),
            'resource' => $resource,
        ]);
    }

    public function revokeAccessToken(string $tokenId): void
    {
        $this->revocations->accessToken($tokenId);
    }

    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return ! AccessToken::query()->whereKey($tokenId)->where('revoked', false)->exists();
    }

    /**
     * The client credentials token just stored, checked against the client
     * read again with a shared lock, which a registration's lock on it
     * (Clients::register()) waits for and makes this wait for: either the
     * registration commits first and this finds it, or this does and the
     * registration revokes the token. Its secrets as they were when it
     * authenticated, the grant, and every scope the token carries.
     *
     * @throws OAuthServerException invalid_client, and the token isn't stored
     */
    private function stillAsAuthenticated(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $client = Client::query()->notRevoked()->whereKey($accessTokenEntity->getClient()->getIdentifier())->sharedLock()->first();
        $scopes = AuthCodeRepository::scopeNames($accessTokenEntity->getScopes());

        if ($client === null
            || $client->secretsDigest() !== $this->request->attributes->get(ClientRepository::AUTHENTICATED_SECRETS)
            || ! $client->handlesGrant('client_credentials')
            || array_diff($scopes, $client->scopes) !== []) {
            throw OAuthServerException::invalidClient(Psr7::request($this->request));
        }
    }

    private static function invalidTarget(string $description): OAuthServerException
    {
        return new OAuthServerException($description, 3, 'invalid_target');
    }

    /** @param  array<string, mixed>  $origin  the code or refresh token and IdP session it came from */
    private function store(AccessTokenEntityInterface $accessTokenEntity, array $origin): void
    {
        (new AccessToken)->forceFill([
            'id' => $accessTokenEntity->getIdentifier(),
            'user_id' => $accessTokenEntity->getUserIdentifier(),
            'client_id' => $accessTokenEntity->getClient()->getIdentifier(),
            'scopes' => AuthCodeRepository::scopeNames($accessTokenEntity->getScopes()),
            'revoked' => false,
            'expires_at' => $this->clock->now()->add($this->timeToLive),
            ...$origin,
        ])->save();
    }
}
