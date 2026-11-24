<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Http\Request;
use Lanyard\OAuth\Psr7;
use Lanyard\OAuth\Servers;
use League\OAuth2\Server\Exception\OAuthServerException;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST {prefix}/token: league's token endpoint, its errors as RFC 6749 5.2
 * says. Only a form body (RFC 6749 4.1.3: application/x-www-form-urlencoded)
 * is taken, so league reads the very parameters Lanyard does: its PSR
 * bridge decodes application/x-json as JSON, which Laravel's request bag,
 * and so the rate limits (ThrottleTokenRequests) and the grant type
 * recorded (IdTokenResponse), leave empty.
 */
final readonly class TokenController
{
    public function __invoke(Request $request, Servers $servers): Response
    {
        $server = $servers->authorization($request);

        return Psr7::toResponse(Psr7::orOAuthError(function () use ($request, $server) {
            if ($request->getContentTypeFormat() !== 'form') {
                throw OAuthServerException::invalidRequest('Content-Type', 'Send the token request as application/x-www-form-urlencoded.');
            }

            return $server->respondToAccessTokenRequest(Psr7::request($request), Psr7::response());
        }));
    }
}
