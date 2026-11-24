<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Lanyard\Access\Access;
use Lanyard\Clients\Clients;
use Lanyard\Clients\MetadataDocuments;
use Lanyard\Clients\Resources;
use Lanyard\Contracts\People;
use Lanyard\Http\BearerToken;
use Lanyard\Http\ClientAuthentication;
use Lanyard\Http\FormBody;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\Signing\Tokens;
use Lanyard\Subjects\Subjects;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * POST {prefix}/introspect (RFC 7662): who an agent's token is for, told
 * only to the client that owns the token's resource, with sub in that
 * client's own sector, and only while the person may still use both the
 * agent's client and the resource's.
 * Anything else is a bare inactive answer, whatever token_type_hint says:
 * an unknown, revoked or expired token, one for this provider itself, a
 * client's own, a refresh token, a token for another client's resource.
 *
 * Only a confidential client may ask (ClientAuthentication; a public one
 * is refused). Once it authenticates, a request counts against that
 * client's limit; one that doesn't against its address, as at the token
 * endpoint (ThrottleTokenRequests). A token that isn't a live one of ours
 * counts against a limit of the client's own: anyone can send junk to its
 * resource, which it has to ask about, and that mustn't use up the limit
 * its agents' real tokens need.
 */
final readonly class IntrospectionController
{
    /** lanyard.rate_limits.introspection_per_minute when a host's published rate_limits array, which replaces the package's whole, leaves it out. */
    private const int INTROSPECTIONS_PER_MINUTE = 600;

    private const array INACTIVE = ['active' => false];

    public function __construct(
        private ClientAuthentication $authentication,
        private Clients $clients,
        private MetadataDocuments $metadataDocuments,
        private Resources $resources,
        private BearerToken $bearerTokens,
        private People $people,
        private Access $access,
        private Subjects $subjects,
        private Tokens $tokens,
        private RateLimiter $limiter,
        private Repository $config,
        private ResponseFactory $responses,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        // Only a form (RFC 7662 2.1), refused before anything is counted:
        // under a JSON type Laravel reads the request bag from the JSON.
        if (! FormBody::is($request)) {
            return $this->answer(['error' => 'invalid_request', 'error_description' => 'Send the request as application/x-www-form-urlencoded.'], 400);
        }

        // The client the request names, as ClientAuthentication reads it.
        $clientId = ClientAuthentication::namedClient($request);
        $perClient = 'lanyard-introspection|'.$clientId;

        $limit = $this->config->get('lanyard.rate_limits.introspection_per_minute', self::INTROSPECTIONS_PER_MINUTE);
        $found = $this->bearerTokens->find(self::parameter($request, 'token') ?? '');
        $counted = $found === null ? $perClient.'|unknown' : $perClient;

        // Naming a client holds a request to its limit; only authenticating
        // uses it up. Checked before authenticating, so junk past its limit
        // costs no secret's hash (userinfo already tells anyone holding a
        // string whether it is a live token).
        foreach (array_unique([$perClient, $counted]) as $key) {
            if ($this->limiter->tooManyAttempts($key, $limit)) {
                return $this->tooManyRequests($key);
            }
        }

        // Only a confidential client may ask, which an operator registers: a
        // public one authenticates by its client_id alone, which anyone can
        // send, and nothing is fetched for one that isn't stored (a metadata document's URL).
        if ($this->clients->stored($clientId)?->confidential() !== true) {
            return $this->refuse($request);
        }

        try {
            $caller = $this->authentication->authenticate($request);
        } catch (OAuthServerException) {
            return $this->refuse($request);
        }

        $this->limiter->hit($counted);

        return $this->answer($this->introspect($found, $caller));
    }

    /** @return array<string, mixed> */
    private function introspect(?AccessToken $found, Client $caller): array
    {
        if ($found === null || $found->user_id === null || $found->resource === null || $this->resources->owner($found->resource)?->id !== $caller->id) {
            return self::INACTIVE;
        }

        // The agent's stored row, never its metadata document fetched again
        // (Clients::find()): the token was issued against one that checked
        // out, and its host being down says nothing about the token.
        $agent = Client::query()->notRevoked()->find($found->client_id);
        $user = $this->people->find($found->user_id);

        if ($agent === null || ($agent->metadata_document && ! $this->metadataDocuments->allows($agent->id))
            || $user === null || ! $this->access->mayUse($found->user_id, $agent) || ! $this->access->mayUse($found->user_id, $caller)) {
            return self::INACTIVE;
        }

        return [
            'active' => true,
            'iss' => $this->tokens->issuer(),
            'sub' => $this->subjects->of($caller, $user),
            'aud' => $found->resource,
            'client_id' => $agent->id,
            'scope' => implode(' ', $found->scopes),
            'iat' => $found->created_at->getTimestamp(),
            'exp' => $found->expires_at->getTimestamp(),
        ];
    }

    /** A failed authentication, counted against the address (RFC 6749 5.2). */
    private function refuse(Request $request): JsonResponse
    {
        $address = 'lanyard-introspection-failures|'.$request->ip();

        if ($this->limiter->tooManyAttempts($address, $this->config->get('lanyard.rate_limits.failed_authentication_per_minute'))) {
            return $this->tooManyRequests($address);
        }

        $this->limiter->hit($address);

        return $this->answer(
            ['error' => 'invalid_client', 'error_description' => 'Client authentication failed: introspection takes a confidential client\'s ID and secret.'],
            401,
            ['WWW-Authenticate' => 'Basic realm="OAuth"'],
        );
    }

    private function tooManyRequests(string $key): JsonResponse
    {
        $seconds = $this->limiter->availableIn($key);

        return $this->answer(['error' => 'invalid_request', 'error_description' => "Too many requests: try again in {$seconds} seconds."], 429, ['Retry-After' => $seconds]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string|int>  $headers
     */
    private function answer(array $body, int $status = 200, array $headers = []): JsonResponse
    {
        return $this->responses->json($body, $status, [...$headers, 'Cache-Control' => 'no-store']);
    }

    /** A form parameter, never the query string. */
    private static function parameter(Request $request, string $name): ?string
    {
        $value = $request->request->get($name);

        return is_string($value) ? $value : null;
    }
}
