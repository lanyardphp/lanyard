<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Request;
use Lanyard\Access\Access;
use Lanyard\Claims\ClaimsRequest;
use Lanyard\Claims\UserClaims;
use Lanyard\Clients\Clients;
use Lanyard\Contracts\People;
use Lanyard\Http\BearerToken;
use Lanyard\Http\Responses\BearerChallenge;
use Lanyard\Signing\Tokens;
use Lanyard\Subjects\Subjects;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET|POST {prefix}/userinfo: the subject the client knows the person by,
 * and the claims the token's scopes and its claims request ask for. The
 * route's middleware has checked the token (AuthenticateUserToken); a
 * person who may no longer use the client (Access) gets the same answer as
 * a revoked token, before anything has revoked it.
 *
 * @internal
 */
final readonly class UserinfoController
{
    public function __construct(
        private People $people,
        private Clients $clients,
        private Access $access,
        private UserClaims $claims,
        private BearerToken $bearerTokens,
        private Tokens $tokens,
        private Subjects $subjects,
        private ResponseFactory $responses,
    ) {}

    public function __invoke(Request $request): Response
    {
        $token = $this->bearerTokens->of($request) ?? throw new LogicException('The route checks the token first (AuthenticateUserToken).');
        $user = $this->people->find((string) $token->user_id);
        $client = $this->clients->find($token->client_id);

        if ($user === null || $client === null || ! $this->access->mayUse((string) $token->user_id, $client)) {
            return BearerChallenge::unauthenticated($request, $this->tokens->issuer());
        }

        $requested = ClaimsRequest::fromArray($token->claims_request ?? [])->in(ClaimsRequest::USERINFO);

        return $this->responses->json([
            'sub' => $this->subjects->of($client, $user),
            ...$this->claims->forUserinfo($user, $client, $token->scopes, $requested),
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
