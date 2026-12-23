<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Request;
use Lanyard\Http\ClientAuthentication;
use Lanyard\OAuth\OpaqueAccessToken;
use Lanyard\OAuth\Psr7;
use Lanyard\OAuth\RefreshTokens;
use Lanyard\OAuth\Revocations;
use League\OAuth2\Server\Exception\OAuthServerException;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST {prefix}/revoke (RFC 7009): a refresh token takes its
 * chain and the chain's access tokens, an access token only itself. A
 * token that isn't the client's, or isn't one at all, gets the same 200
 * and changes nothing, so the endpoint can't tell anyone whether a token
 * exists or whose it is: on purpose, against 2.1's unauthorized_client.
 *
 * @internal
 */
final readonly class RevocationController
{
    public function __construct(
        private ClientAuthentication $clients,
        private RefreshTokens $refreshTokens,
        private OpaqueAccessToken $accessTokens,
        private Revocations $revocations,
        private ResponseFactory $responses,
    ) {}

    public function __invoke(Request $request): Response
    {
        return Psr7::orOAuthError(function () use ($request) {
            $client = $this->clients->authenticate($request);
            $token = $request->request->get('token');

            if (! is_string($token) || $token === '') {
                throw OAuthServerException::invalidRequest('token');
            }

            // token_type_hint is never read: each format verifies under a
            // secret of its own, so both are tried and a wrong hint can't
            // change the outcome (2.1).
            $refreshTokenId = $this->refreshTokens->idFrom($token);
            $accessTokenId = $this->accessTokens->idFrom($token);

            if ($refreshTokenId !== null) {
                $this->revocations->chainAt($client, $refreshTokenId);
            }

            if ($accessTokenId !== null) {
                $this->revocations->accessTokenAt($client, $accessTokenId);
            }

            return $this->responses->make('');
        });
    }
}
