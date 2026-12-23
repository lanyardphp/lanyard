<?php

namespace Lanyard\OAuth;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Lanyard\Claims\ClaimsRequest;
use Lanyard\Events\TokenIssued;
use Lanyard\Models\RefreshToken;
use Lanyard\OAuth\Repositories\AuthCodeRepository;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;
use SensitiveParameter;

/**
 * League's token response, which checks every authorization code exchange
 * (Redemptions) and adds an id_token (IdTokens) for one with the openid
 * scope, and for a refresh with it, and hands out refresh tokens in
 * Lanyard's format (RefreshTokens).
 * Built for one request (Servers), which league clones it for.
 *
 * @internal
 */
final class IdTokenResponse extends BearerTokenResponse
{
    public function __construct(
        private readonly Request $request,
        private readonly AuthCodes $codes,
        private readonly IdTokens $idTokens,
        private readonly Dispatcher $events,
        private readonly Redemptions $redemptions,
        private readonly RefreshTokens $refreshTokens,
    ) {}

    protected function getExtraParams(#[SensitiveParameter] AccessTokenEntityInterface $accessToken): array
    {
        // The form body's, as league reads it (TokenController takes no other).
        $grantType = (string) $this->request->request->get('grant_type');
        $codeId = $this->request->attributes->get(AuthCodeRepository::REDEEMING);
        $context = null;
        $extra = [];

        if (is_string($codeId)) {
            $context = $this->codes->context($codeId);
            $extra = $this->redeem($codeId, $accessToken, $context);
        }

        $refreshing = $this->request->attributes->get(RefreshTokenGrant::REFRESHING);
        $session = $refreshing instanceof RefreshToken ? $refreshing->idp_session_id : $context['session'] ?? null;

        if ($refreshing instanceof RefreshToken && in_array('openid', AuthCodeRepository::scopeNames($accessToken->getScopes()), true)) {
            $extra = ['id_token' => $this->idTokens->refreshed($refreshing, $accessToken)];
        }

        $this->events->dispatch(new TokenIssued($accessToken->getClient()->getIdentifier(), $accessToken->getUserIdentifier(), $grantType, $session, $context['acr'] ?? null, $context['amr'] ?? []));

        return $extra;
    }

    /**
     * League calls this for the refresh token only, with its payload, which
     * it would encrypt with the per-request key no later request has
     * (Servers): the token is Lanyard's own instead.
     */
    protected function encrypt(string $unencryptedData): string
    {
        return $this->refreshTokens->format($this->refreshToken->getIdentifier());
    }

    /**
     * @param  array{nonce: string|null, acr: string, level: string, amr: list<string>, auth_time: int, session: string, claims: ClaimsRequest}  $context
     * @return array{id_token?: string}
     */
    private function redeem(string $codeId, AccessTokenEntityInterface $accessToken, array $context): array
    {
        if (in_array('openid', AuthCodeRepository::scopeNames($accessToken->getScopes()), true)) {
            return ['id_token' => $this->idTokens->issue($codeId, $accessToken, $context)];
        }

        // Without openid nobody signs in to the client: no grant, no sid.
        $this->redemptions->redeem($codeId, $accessToken, $context, signIn: fn () => null);

        return [];
    }
}
