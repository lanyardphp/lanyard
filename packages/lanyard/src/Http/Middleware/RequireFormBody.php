<?php

namespace Lanyard\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Lanyard\Http\FormBody;
use Lanyard\OAuth\Psr7;
use League\OAuth2\Server\Exception\OAuthServerException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The token, revocation and introspection endpoints take a form body only
 * (FormBody; RFC 6749 4.1.3, RFC 7009 2.1, RFC 7662 2.1). Anything else is
 * refused with 400 invalid_request in RFC 6749 5.2's format before the
 * rate limits (ThrottleTokenRequests) read it: under a JSON type Laravel's
 * request bag is the JSON, which names a client the endpoint never reads,
 * so a 429 must never come back where the 400 is due, and a refused body
 * counts against nobody. The refusal is no-store, as the endpoints' other
 * answers are.
 *
 * @internal
 */
final class RequireFormBody
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! FormBody::is($request)) {
            return Psr7::toResponse(
                OAuthServerException::invalidRequest('Content-Type', 'Send the request as application/x-www-form-urlencoded.')
                    ->generateHttpResponse(Psr7::response()->withHeader('Cache-Control', 'no-store')),
            );
        }

        return $next($request);
    }
}
