<?php

namespace Lanyard\Connect\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Lanyard\Connect\AgentTokens;
use Lanyard\Connect\ConnectMisconfigured;
use Lanyard\Connect\OidcClient;
use Lanyard\Connect\ProviderUnreachable;
use Lanyard\Connect\ShadowUsers;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * For an MCP server's routes (laravel/mcp's Mcp::web()->middleware()): an
 * agent's bearer token, checked at the default provider's introspection
 * endpoint as this app's client (AgentTokens), must be active, bound to this
 * server's resource (lanyard-connect.agents.resource, never a URL built from
 * the request) and carry mcp:use. The person's shadow user, created on first
 * use as at sign in, is then the request's user, for this request only.
 * Refusals are RFC 6750's: 401 invalid_token, 403 insufficient_scope. A
 * provider that can't be reached or is limiting this app's introspections
 * (429) says nothing about the token: 503, with the provider's Retry-After.
 */
class AuthenticateAgent
{
    public const string SCOPE = 'mcp:use';

    /** The request attribute holding the agent: ['client_id' => …, 'scopes' => [...]]. */
    public const string AGENT = 'lanyard.agent';

    /** @internal the container builds it */
    public function __construct(
        private readonly OidcClient $oidc,
        private readonly AgentTokens $tokens,
        private readonly ShadowUsers $users,
        private readonly Auth $auth,
        private readonly Repository $config,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $log,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $resource = $this->resource();
        $token = $request->bearerToken();

        // RFC 6750 3.1: no error code for a request that sent no token.
        if ($token === null || $token === '') {
            return $this->challenge($resource, 401);
        }

        try {
            $claims = $this->tokens->introspect($this->oidc, $token);
        } catch (ProviderUnreachable|RequestException $exception) {
            if ($exception instanceof RequestException && $exception->response->status() !== 429) {
                throw $exception;
            }

            return new JsonResponse(['error' => 'temporarily_unavailable'], 503, array_filter(['Retry-After' => $exception instanceof RequestException ? $exception->response->header('Retry-After') : '']));
        }

        if (($refusal = $this->refusal($claims, $resource)) !== null) {
            $this->log->info("An agent's token was refused: {$refusal}.", ['resource' => $resource]);

            return $this->challenge($resource, 401, 'invalid_token');
        }

        $scopes = explode(' ', is_string($claims['scope'] ?? null) ? $claims['scope'] : '');

        if (! in_array(self::SCOPE, $scopes, true)) {
            return $this->challenge($resource, 403, 'insufficient_scope');
        }

        $this->auth->guard()->setUser($this->users->for($this->oidc->provider, $claims['sub']));
        $request->attributes->set(self::AGENT, ['client_id' => $claims['client_id'] ?? null, 'scopes' => $scopes]);

        return $next($request);
    }

    /**
     * Why the introspection answer doesn't let the token in here (its scope
     * aside), or null when it does.
     *
     * @param  array<string, mixed>  $claims
     */
    private function refusal(array $claims, string $resource): ?string
    {
        $issuer = $this->oidc->provider->issuer;

        return match (true) {
            ($claims['active'] ?? false) !== true => 'inactive',
            ($claims['iss'] ?? $issuer) !== $issuer => 'issued by someone else',
            ! in_array($resource, (array) ($claims['aud'] ?? []), true) => 'bound to another resource',
            ! is_int($claims['exp'] ?? null) || $claims['exp'] <= $this->clock->now()->getTimestamp() => 'expired or no exp',
            ! is_string($claims['sub'] ?? null) || $claims['sub'] === '' => 'no subject',
            default => null,
        };
    }

    private function resource(): string
    {
        $resource = $this->config->get('lanyard-connect.agents.resource');

        if (! is_string($resource) || ! str_starts_with($resource, 'https://')) {
            throw ConnectMisconfigured::noAgentResource();
        }

        return $resource;
    }

    /**
     * The challenge laravel/mcp's clients follow. laravel/mcp replaces a
     * 401's WWW-Authenticate with its own, which names the same metadata;
     * it leaves a 403's alone.
     */
    private function challenge(string $resource, int $status, ?string $error = null): JsonResponse
    {
        $parameters = array_filter([
            'realm' => 'mcp',
            'error' => $error,
            'scope' => self::SCOPE,
            // RFC 9728 3.1: the well-known segment between the resource's host
            // and its path, where laravel/mcp's oauthRoutes() serve it.
            'resource_metadata' => preg_replace('#^(https://[^/?]+)#', '$1/.well-known/oauth-protected-resource', rtrim($resource, '/')),
        ]);

        $challenge = 'Bearer '.implode(', ', array_map(fn (string $name, string $value) => "{$name}=\"{$value}\"", array_keys($parameters), $parameters));

        return new JsonResponse($error === null ? (object) [] : ['error' => $error], $status, ['WWW-Authenticate' => $challenge]);
    }
}
