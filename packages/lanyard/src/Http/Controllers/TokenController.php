<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Http\Request;
use Lanyard\OAuth\Psr7;
use Lanyard\OAuth\Servers;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST {prefix}/token: league's token endpoint, its errors as RFC 6749 5.2
 * says. Only a form body reaches it (RequireFormBody), so league reads the very
 * parameters Lanyard does: its PSR bridge decodes application/x-json as
 * JSON, which Laravel's request bag, and so the rate limits
 * (ThrottleTokenRequests) and the grant type recorded (IdTokenResponse),
 * leave empty.
 *
 * @internal
 */
final readonly class TokenController
{
    public function __invoke(Request $request, Servers $servers): Response
    {
        $server = $servers->authorization($request);

        return Psr7::toResponse(Psr7::orOAuthError(fn () => $server->respondToAccessTokenRequest(Psr7::request($request), Psr7::response())));
    }
}
