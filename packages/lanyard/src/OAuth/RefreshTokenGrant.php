<?php

namespace Lanyard\OAuth;

use DateInterval;
use Illuminate\Http\Request;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant as LeagueRefreshTokenGrant;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * League's refresh token grant, reading Lanyard's own tokens (RefreshTokens)
 * and checking each refresh as Refreshes says, instead of decrypting
 * league's payload. The token being used is put on the request, so the
 * tokens that replace it carry on what it was issued for (REFRESHING).
 * Built for one request (Servers).
 *
 * @internal
 */
final class RefreshTokenGrant extends LeagueRefreshTokenGrant
{
    /** The request attribute holding the refresh token being used. */
    public const string REFRESHING = 'lanyard.refreshing';

    public function __construct(RefreshTokenRepositoryInterface $refreshTokenRepository, private readonly Request $request, private readonly Refreshes $refreshes)
    {
        parent::__construct($refreshTokenRepository);
    }

    public function respondToAccessTokenRequest(ServerRequestInterface $request, ResponseTypeInterface $responseType, DateInterval $accessTokenTTL): ResponseTypeInterface
    {
        return $this->refreshes->refresh(fn () => parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL));
    }

    /**
     * @return array{client_id: string, refresh_token_id: string, access_token_id: string, scopes: list<string>, user_id: string, expire_time: int}
     *
     * @throws OAuthServerException
     */
    protected function validateOldRefreshToken(ServerRequestInterface $request, string $clientId): array
    {
        $sent = $this->getRequestParameter('refresh_token', $request) ?? throw OAuthServerException::invalidRequest('refresh_token');
        $token = $this->refreshes->use($sent, $clientId);

        $this->request->attributes->set(self::REFRESHING, $token);

        return [
            'client_id' => $token->client_id,
            'refresh_token_id' => $token->id,
            'access_token_id' => $token->access_token_id,
            'scopes' => $token->scopes,
            'user_id' => $token->user_id,
            'expire_time' => $token->expires_at->getTimestamp(),
        ];
    }
}
