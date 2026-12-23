<?php

namespace Lanyard\OAuth;

use Illuminate\Contracts\Auth\Authenticatable;
use Lanyard\Claims\ClaimsRequest;
use Lanyard\Claims\UserClaims;
use Lanyard\Contracts\People;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\OAuth\Repositories\AuthCodeRepository;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\Sessions\IdpSessions;
use Lanyard\Signing\Tokens;
use Lanyard\Subjects\Subjects;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * The ID token for an authorization code redeemed with the openid scope
 * (IdTokenResponse), only for a redemption that holds (Redemptions): the
 * user and the client are then recorded as signed in to each other with the
 * scopes granted (Subjects::grant()) and given the session's sid, while the
 * redemption has the client locked. A refresh with the openid scope gets
 * one too, for the sign in its chain began with.
 *
 * @internal
 */
final readonly class IdTokens
{
    public function __construct(
        private Redemptions $redemptions,
        private IdpSessions $sessions,
        private UserClaims $claims,
        private Tokens $tokens,
        private Subjects $subjects,
        private People $people,
        private RefreshTokens $refreshTokens,
        private SecurityEvents $events,
    ) {}

    /**
     * @param  array{nonce: string|null, acr: string, level: string, amr: list<string>, auth_time: int, session: string, claims: ClaimsRequest}  $context  the code's (AuthCodes::context())
     *
     * @throws OAuthServerException
     */
    public function issue(string $codeId, AccessTokenEntityInterface $accessToken, array $context): string
    {
        $scopes = AuthCodeRepository::scopeNames($accessToken->getScopes());

        [$user, $client, $sub, $sid] = $this->redemptions->redeem($codeId, $accessToken, $context, function (Authenticatable $user, Client $client) use ($scopes, $context) {
            $sub = $this->subjects->grant($client, $user, $scopes);

            return [$user, $client, $sub, $this->sessions->sid($context['session'], $client->id, $sub)];
        });

        $this->events->levelTold($client->id, $context);

        return $this->tokens->idToken($client->id, $sub, $sid, $this->claims->forIdToken($user, $client, $scopes, $context['claims']->in(ClaimsRequest::ID_TOKEN)), $context);
    }

    /**
     * The ID token for a refresh that held (Refreshes): the chain's sign in
     * again, with the same sub, sid, auth_time, acr, amr and claims request,
     * for the scopes this refresh granted, and no nonce (OIDC Core 12.2).
     *
     * @throws OAuthServerException
     */
    public function refreshed(RefreshToken $token, AccessTokenEntityInterface $accessToken): string
    {
        $context = $this->refreshTokens->contextOf($token);
        $client = Client::query()->findOrFail($token->client_id);
        $user = $this->people->find($token->user_id) ?? throw OAuthServerException::invalidGrant('The user this refresh token was issued for is gone.');
        $scopes = AuthCodeRepository::scopeNames($accessToken->getScopes());
        $sub = $this->subjects->of($client, $user);

        return $this->tokens->idToken($client->id, $sub, $this->sessions->sid($context['session'], $client->id, $sub), $this->claims->forIdToken($user, $client, $scopes, $context['claims']->in(ClaimsRequest::ID_TOKEN)), $context);
    }
}
