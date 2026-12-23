<?php

namespace Lanyard\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Lanyard\Http\BearerToken;
use Lanyard\Http\Responses\BearerChallenge;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rate limits at userinfo (lanyard.rate_limits). A request whose
 * access token checks out counts against that token and against the client
 * it was issued to; one whose token doesn't against its address. So clients
 * behind one address (a NAT) never use up each other's limit, someone
 * else's failures never hold back a valid token, and one token (a stolen
 * one, say) can't use up its client's limit, which every sign in to the
 * client needs. Listed before AuthenticateUserToken on the route, and
 * refuses in RFC 6750 3's format, with Retry-After.
 *
 * @internal
 */
class ThrottleUserinfoRequests
{
    public function __construct(private readonly RateLimiter $limiter, private readonly Repository $config, private readonly BearerToken $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->tokens->of($request);

        $limits = $token === null
            ? ['lanyard-userinfo-failures|'.$request->ip() => $this->config->get('lanyard.rate_limits.failed_authentication_per_minute')]
            : [
                'lanyard-userinfo-token|'.$token->id => $this->config->get('lanyard.rate_limits.userinfo_per_token_per_minute'),
                'lanyard-userinfo|'.$token->client_id => $this->config->get('lanyard.rate_limits.userinfo_per_minute'),
            ];

        foreach ($limits as $key => $limit) {
            if ($this->limiter->tooManyAttempts($key, $limit)) {
                return $this->tooManyRequests($key);
            }
        }

        foreach (array_keys($limits) as $key) {
            $this->limiter->hit($key);
        }

        return $next($request);
    }

    private function tooManyRequests(string $key): JsonResponse
    {
        $seconds = $this->limiter->availableIn($key);

        return BearerChallenge::invalidRequest(429, "Too many requests: try again in {$seconds} seconds.", ['Retry-After' => $seconds]);
    }
}
