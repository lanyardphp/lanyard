<?php

namespace Lanyard\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Lanyard\Http\BearerToken;
use Lanyard\Http\Responses\BearerChallenge;
use Lanyard\Models\AccessToken;
use Lanyard\Signing\Tokens;
use Symfony\Component\HttpFoundation\Response;

/**
 * A route of Lanyard's that takes an access token, refusing as RFC 6750 3
 * says: 401 with a realm when none came, invalid_token when it doesn't check
 * out or isn't one this route takes, 403 insufficient_scope when it lacks a
 * scope the route names. No guard is involved: the host's own guards, and
 * anything a host's Passport reads, never see these tokens.
 *
 * @internal
 */
abstract class ValidateToken
{
    public function __construct(private readonly BearerToken $bearerTokens, private readonly Tokens $tokens) {}

    /** The middleware for a route that takes these scopes. */
    public static function using(string ...$scopes): string
    {
        return static::class.':'.implode(',', $scopes);
    }

    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        $token = $this->bearerTokens->of($request);

        if ($token === null || ! $this->accepts($token)) {
            return BearerChallenge::unauthenticated($request, $this->tokens->issuer());
        }

        if (array_diff($scopes, $token->scopes) !== []) {
            return BearerChallenge::insufficientScope($scopes);
        }

        return $next($request);
    }

    /** Whether this route takes the token: whose it is, and where it may be used. */
    abstract protected function accepts(AccessToken $token): bool;
}
