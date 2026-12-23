<?php

namespace Lanyard\OAuth\Repositories;

use Illuminate\Http\Request;
use Lanyard\Models\AuthCode;
use Lanyard\OAuth\Entities\AuthCodeEntity;
use Lanyard\OAuth\Revocations;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;

/**
 * Codes, stored with the OpenID Connect context of the authorize request
 * (nonce, acr, amr, auth_time, the IdP session, the claims request) and the
 * resource its token is bound to, for the token endpoint to read back
 * (AuthCodes): no race between two sign ins of the same user and client.
 *
 * A code redeemed a second time takes every token it gave with it
 * (RFC 6749 4.1.2): the attacker and the client can't be told apart.
 *
 * @internal
 */
final readonly class AuthCodeRepository implements AuthCodeRepositoryInterface
{
    /** The request attribute the authorize controller puts the context in. */
    public const string CONTEXT = 'lanyard.context';

    /** The request attribute the authorize controller puts the resource the code's token is bound to in, if any. */
    public const string RESOURCE = 'lanyard.resource';

    /** The request attribute holding the ID of the code being redeemed. */
    public const string REDEEMING = 'lanyard.redeeming';

    public function __construct(private Request $request, private Revocations $revocations) {}

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCodeEntity;
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $context = $this->request->attributes->get(self::CONTEXT);

        (new AuthCode)->forceFill([
            'id' => $authCodeEntity->getIdentifier(),
            'user_id' => $authCodeEntity->getUserIdentifier(),
            'client_id' => $authCodeEntity->getClient()->getIdentifier(),
            'scopes' => self::scopeNames($authCodeEntity->getScopes()),
            'revoked' => false,
            'expires_at' => $authCodeEntity->getExpiryDateTime(),
            'context' => is_array($context) ? json_encode($context, JSON_THROW_ON_ERROR) : null,
            'resource' => $this->request->attributes->get(self::RESOURCE),
        ])->save();
    }

    /**
     * League asks this once per redemption, after opening the code and
     * before issuing anything: where a code redeemed again is caught, and
     * where the code being redeemed becomes known, so the access token can
     * be tied to it (AccessTokenRepository). A code that isn't stored any
     * more counts as revoked.
     */
    public function isAuthCodeRevoked(string $codeId): bool
    {
        if (! AuthCode::query()->whereKey($codeId)->where('revoked', false)->exists()) {
            $this->revocations->ofCode($codeId);

            return true;
        }

        $this->request->attributes->set(self::REDEEMING, $codeId);

        return false;
    }

    /**
     * Only one redemption gets to revoke the code. Another one that got past
     * isAuthCodeRevoked() at the same moment learns here that it came second.
     */
    public function revokeAuthCode(string $codeId): void
    {
        $revoked = $this->revocations->codes(AuthCode::query()->whereKey($codeId));

        if ($revoked === 0) {
            $this->revocations->ofCode($codeId);

            throw OAuthServerException::invalidGrant('Authorization code has been revoked');
        }
    }

    /**
     * @param  array<ScopeEntityInterface>  $scopes
     * @return list<string>
     */
    public static function scopeNames(array $scopes): array
    {
        return array_values(array_map(fn (ScopeEntityInterface $scope) => $scope->getIdentifier(), $scopes));
    }
}
