<?php

namespace Lanyard\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Lanyard\Clients\Clients;
use Lanyard\OAuth\Repositories\ClientRepository;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rate limits at the token and revocation endpoints, one budget for both
 * (lanyard.rate_limits). A
 * request whose client authenticates counts against that client; one that
 * doesn't (no or an unknown client, a wrong secret) against its address. So
 * clients behind one address (a NAT) never use up each other's limit, and
 * someone else's failures never hold back a client that authenticates.
 * A public client never authenticates (league asks nothing of it), and
 * anyone can name one, so its requests count against it and their address
 * together, never as failed authentications.
 * Refused in RFC 6749 5.2's format, with Retry-After.
 */
class ThrottleTokenRequests
{
    public function __construct(private readonly RateLimiter $limiter, private readonly Repository $config, private readonly ResponseFactory $responses, private readonly Clients $clients) {}

    public function handle(Request $request, Closure $next): Response
    {
        $clientId = $this->namedClient($request);
        // The stored row, never a metadata document fetched before any limit applies.
        $client = $this->clients->stored($clientId);
        $public = $client?->confidential() === false;

        // Only requests that authenticated count against a confidential
        // client, so naming one is enough to be held to its limit, never to
        // use it up.
        $named = $public ? self::publicClientKey($clientId, $request) : self::clientKey($clientId);

        if ($this->limiter->tooManyAttempts($named, $this->config->get('lanyard.rate_limits.token_per_minute'))) {
            return $this->tooManyRequests($named);
        }

        $address = 'lanyard-token-failures|'.$request->ip();
        $failuresAllowed = $this->config->get('lanyard.rate_limits.failed_authentication_per_minute');

        // A client that isn't stored can't authenticate (an agent's row is
        // stored at authorize), so an address over its limit is refused
        // before a metadata document is fetched for it.
        if ($client === null && $this->limiter->tooManyAttempts($address, $failuresAllowed)) {
            return $this->tooManyRequests($address);
        }

        $response = $next($request);

        if ($public) {
            $this->limiter->hit($named);

            return $response;
        }

        $authenticated = $request->attributes->get(ClientRepository::AUTHENTICATED);

        if (is_string($authenticated)) {
            $this->limiter->hit(self::clientKey($authenticated));

            return $response;
        }

        if ($this->limiter->tooManyAttempts($address, $failuresAllowed)) {
            return $this->tooManyRequests($address);
        }

        $this->limiter->hit($address);

        return $response;
    }

    /** The client the request names, read as league reads it: the form body first, then HTTP Basic, never the query string. */
    private function namedClient(Request $request): string
    {
        $id = $request->request->get('client_id') ?? $request->getUser();

        return is_string($id) ? $id : '';
    }

    private static function clientKey(string $clientId): string
    {
        return 'lanyard-token|'.$clientId;
    }

    private static function publicClientKey(string $clientId, Request $request): string
    {
        return 'lanyard-token-public|'.$clientId.'|'.$request->ip();
    }

    private function tooManyRequests(string $key): JsonResponse
    {
        $seconds = $this->limiter->availableIn($key);

        return $this->responses->json([
            'error' => 'invalid_request',
            'error_description' => "Too many requests: try again in {$seconds} seconds.",
        ], 429, ['Retry-After' => $seconds, 'Cache-Control' => 'no-store']);
    }
}
