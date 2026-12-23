<?php

namespace Lanyard\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as IlluminateResponse;
use Lanyard\Http\BearerToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * A protected resource turning a request away, as RFC 6750 3 says
 * (https://www.rfc-editor.org/rfc/rfc6750#section-3): a WWW-Authenticate
 * challenge with the Bearer scheme, its error code (3.1) repeated in a JSON
 * body. A request without any token gets a challenge without an error code,
 * with the realm its caller gives (the issuer).
 *
 * @internal
 */
final class BearerChallenge
{
    /** A request whose token didn't check out, or that came without one. */
    public static function unauthenticated(Request $request, string $realm): Response
    {
        return BearerToken::sent($request) === '' ? self::missingToken($realm) : self::invalidToken();
    }

    /** @param  array<string>  $scopes  what the token would need */
    public static function insufficientScope(array $scopes): JsonResponse
    {
        return self::error(403, ['error' => 'insufficient_scope', 'scope' => implode(' ', $scopes)]);
    }

    /** @param  array<string, string|int>  $headers */
    public static function invalidRequest(int $status, string $description, array $headers = []): JsonResponse
    {
        return self::error($status, ['error' => 'invalid_request', 'error_description' => $description], $headers);
    }

    /**
     * No token at all, or another scheme: "SHOULD NOT include an error code
     * or other error information" (3.1). The realm is there because the
     * scheme "MUST be followed by one or more auth-param values" (3).
     */
    private static function missingToken(string $realm): Response
    {
        return new IlluminateResponse(status: 401, headers: ['WWW-Authenticate' => 'Bearer realm="'.$realm.'"']);
    }

    /** Unknown, expired or revoked, or a token this resource doesn't take. */
    private static function invalidToken(): JsonResponse
    {
        return self::error(401, [
            'error' => 'invalid_token',
            'error_description' => 'The access token is invalid, expired or revoked, or not meant for this resource.',
        ]);
    }

    /**
     * @param  array<string, string>  $parameters  the challenge's auth-params, and the body
     * @param  array<string, string|int>  $headers
     */
    private static function error(int $status, array $parameters, array $headers = []): JsonResponse
    {
        $challenge = collect($parameters)->map(fn (string $value, string $name) => "{$name}=\"{$value}\"")->implode(', ');

        return new JsonResponse($parameters, $status, ['WWW-Authenticate' => "Bearer {$challenge}", ...$headers]);
    }
}
