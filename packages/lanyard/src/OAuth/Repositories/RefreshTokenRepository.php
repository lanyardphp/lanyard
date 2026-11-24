<?php

namespace Lanyard\OAuth\Repositories;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Lanyard\Models\AccessToken;
use Lanyard\Models\RefreshToken;
use Lanyard\OAuth\AuthCodes;
use Lanyard\OAuth\Entities\RefreshTokenEntity;
use Lanyard\OAuth\RefreshTokenGrant;
use Lanyard\OAuth\RefreshTokens;
use Lanyard\OAuth\Revocations;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use LogicException;
use Psr\Clock\ClockInterface;

/**
 * Refresh tokens, for clients registered for the grant (league asks the
 * client first). Each is stored with what it was issued for: a code's sign
 * in starts a chain, and a refresh hands its token's on to the next one
 * unchanged, scopes included (RFC 6749 6), so every token of a chain dies
 * with the same IdP session (Revocations).
 *
 * Each expires a time to live after it's stored by Laravel's clock, which
 * a refresh checks it by (Refreshes), as access tokens are dated
 * (AccessTokenRepository), never by league's date on the entity.
 */
final readonly class RefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    public function __construct(
        private Request $request,
        private AuthCodes $codes,
        private RefreshTokens $tokens,
        private ClockInterface $clock,
        private Revocations $revocations,
    ) {}

    public function getNewRefreshToken(): RefreshTokenEntityInterface
    {
        return new RefreshTokenEntity;
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $accessToken = $refreshTokenEntity->getAccessToken();

        (new RefreshToken)->forceFill([
            'id' => $refreshTokenEntity->getIdentifier(),
            'access_token_id' => $accessToken->getIdentifier(),
            'client_id' => $accessToken->getClient()->getIdentifier(),
            'user_id' => $accessToken->getUserIdentifier(),
            'revoked' => false,
            'expires_at' => $this->clock->now()->add($this->tokens->timeToLive()),
            ...$this->issuedFor($accessToken),
        ])->save();
    }

    public function revokeRefreshToken(string $tokenId): void
    {
        $this->revocations->refreshToken($tokenId);
    }

    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return ! RefreshToken::query()->whereKey($tokenId)->where('revoked', false)->exists();
    }

    /**
     * What the token is issued for: the refreshed token's, or the sign in of
     * the code being redeemed, which starts a chain.
     *
     * @return array<string, mixed>
     */
    private function issuedFor(AccessTokenEntityInterface $accessToken): array
    {
        $refreshing = $this->request->attributes->get(RefreshTokenGrant::REFRESHING);

        if ($refreshing instanceof RefreshToken) {
            return $refreshing->only(['chain_id', 'scopes', 'acr', 'context', 'idp_session_id', 'resource']);
        }

        $codeId = $this->request->attributes->get(AuthCodeRepository::REDEEMING);

        if (! is_string($codeId)) {
            throw new LogicException('A refresh token is issued only for a code redeemed or a refresh token used.');
        }

        $context = $this->codes->context($codeId);

        return [
            'chain_id' => Str::random(40),
            'scopes' => AuthCodeRepository::scopeNames($accessToken->getScopes()),
            'acr' => $context['acr'],
            'context' => $this->tokens->seal($context, $this->codes->levelOf($codeId)),
            'idp_session_id' => $context['session'],
            'resource' => AccessToken::query()->whereKey($accessToken->getIdentifier())->value('resource'),
        ];
    }
}
