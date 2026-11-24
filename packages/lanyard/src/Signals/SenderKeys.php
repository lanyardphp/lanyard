<?php

namespace Lanyard\Signals;

use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use Illuminate\Contracts\Cache\Factory as Caches;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Lanyard\Models\SignalSender;
use Lanyard\Security\HttpsRequirement;
use Lanyard\Security\PublicConnection;
use Throwable;

/**
 * A sender's public keys, from its JWKS: inline, or fetched from its URI
 * the way the IdP makes every request of its own (PublicConnection: only
 * public addresses outside local and testing), never through a redirect,
 * at most MAX_BYTES, within TIMEOUT seconds. A fetched JWKS is kept in
 * Laravel's cache for CACHED_FOR seconds, and fetched again for a kid it
 * doesn't hold at most once a minute per sender, as connect's OidcClient
 * does, so a stream of SETs naming made-up kids can't make the IdP fetch on
 * each. Until a JWKS is kept, a SET waits for the next fetch: a failed
 * fetch, or one under way, leaves its keys unavailable for now, not wrong.
 * Nothing is kept on this object, which a long-lived worker shares.
 *
 * Each RSA key verifies RS256 and each EC P-256 key ES256; any other entry
 * (another key type, curve or use, or a key that names another algorithm)
 * is skipped (RFC 7517 section 5). A JWKS holding a symmetric (oct) key or
 * any private member is refused whole: a key a sender publishes is public.
 */
final readonly class SenderKeys
{
    /** The most of a JWKS read. */
    public const int MAX_BYTES = 32768;

    /** How long, in seconds, a JWKS URI has to answer. */
    public const int TIMEOUT = 3;

    /** How long, in seconds, a fetched JWKS is kept. */
    public const int CACHED_FOR = 3600;

    /** At most one fetch per sender in this many seconds. */
    public const int FETCH_EVERY = 60;

    /** RFC 7518 section 6: the members only a private key has, and an oct key's secret (k). */
    private const array PRIVATE_MEMBERS = ['d', 'p', 'q', 'dp', 'dq', 'qi', 'oth', 'k'];

    public function __construct(
        private Factory $http,
        private Caches $caches,
        private HttpsRequirement $https,
        private Repository $config,
    ) {}

    /**
     * The sender's key with this kid, or its one key when the SET names
     * none; null when it has no such key (or, without a kid, more than one).
     *
     * @throws UnusableJwks when its JWKS can't be used
     * @throws JwksUnavailable when its JWKS can't be fetched, or none is kept and it was fetched less than a minute ago (that fetch failed, or is still under way)
     */
    public function find(SignalSender $sender, ?string $kid): ?Key
    {
        if ($sender->jwks_uri === null) {
            return self::pick(self::keys(self::decode((string) $sender->jwks)), $kid);
        }

        $cache = $this->caches->store();
        $cached = $cache->get($this->cacheKey($sender, 'jwks'));
        $key = is_array($cached) ? self::pick(self::keys($cached), $kid) : null;

        if ($key === null && $cache->add($this->cacheKey($sender, 'fetched'), true, self::FETCH_EVERY)) {
            $jwks = $this->fetch($sender->jwks_uri);
            $cache->put($this->cacheKey($sender, 'jwks'), $jwks, self::CACHED_FOR);
            $key = self::pick(self::keys($jwks), $kid);
        } elseif ($key === null && ! is_array($cached)) {
            throw new JwksUnavailable("The JWKS at {$sender->jwks_uri} was fetched less than a minute ago, and that fetch failed or is still under way.");
        }

        return $key;
    }

    /**
     * The keys a JWKS holds that verify RS256 or ES256, each with its kid.
     *
     * @param  array<mixed>  $jwks
     * @return list<array{kid: string|null, key: Key}>
     *
     * @throws UnusableJwks for something that isn't a JWKS, or one holding a symmetric or private key
     */
    public static function keys(array $jwks): array
    {
        $entries = $jwks['keys'] ?? null;

        if (! is_array($entries) || ! array_is_list($entries)) {
            throw new UnusableJwks('A JWKS is a JSON object with a "keys" array (RFC 7517 section 5).');
        }

        $keys = [];

        foreach ($entries as $jwk) {
            if (! is_array($jwk)) {
                throw new UnusableJwks('Each of a JWKS\'s keys is a JSON object (RFC 7517 section 5).');
            }

            if (($jwk['kty'] ?? null) === 'oct' || array_intersect_key($jwk, array_flip(self::PRIVATE_MEMBERS)) !== []) {
                throw new UnusableJwks('The JWKS holds a secret: a symmetric (oct) key or a private key. A sender signs with its private key and publishes only the public half; one it has shared should be replaced.');
            }

            $algorithm = self::algorithmFor($jwk);

            if ($algorithm !== null) {
                $keys[] = ['kid' => is_string($jwk['kid'] ?? null) ? $jwk['kid'] : null, 'key' => self::parse($jwk, $algorithm)];
            }
        }

        return $keys;
    }

    /**
     * @return array<mixed>
     *
     * @throws UnusableJwks when it isn't a JSON object
     */
    public static function decode(string $json): array
    {
        $jwks = json_decode($json, true);

        return is_array($jwks) ? $jwks : throw new UnusableJwks('A JWKS is a JSON object with a "keys" array (RFC 7517 section 5).');
    }

    /**
     * RS256 for an RSA signing key, ES256 for an EC P-256 one, or null for
     * anything else, which is skipped.
     *
     * @param  array<mixed>  $jwk
     */
    private static function algorithmFor(array $jwk): ?string
    {
        $algorithm = match (true) {
            ($jwk['kty'] ?? null) === 'RSA' => 'RS256',
            ($jwk['kty'] ?? null) === 'EC' && ($jwk['crv'] ?? null) === 'P-256' => 'ES256',
            default => null,
        };

        return ($jwk['alg'] ?? $algorithm) === $algorithm && ($jwk['use'] ?? 'sig') === 'sig' ? $algorithm : null;
    }

    /**
     * @param  array<mixed>  $jwk
     *
     * @throws UnusableJwks
     */
    private static function parse(array $jwk, string $algorithm): Key
    {
        try {
            $key = JWK::parseKey([...$jwk, 'alg' => $algorithm]);
        } catch (Throwable $exception) {
            throw new UnusableJwks("The JWKS holds a {$jwk['kty']} key that isn't one: {$exception->getMessage()}", previous: $exception);
        }

        return $key ?? throw new UnusableJwks("The JWKS holds a {$jwk['kty']} key that isn't one.");
    }

    /** @param  list<array{kid: string|null, key: Key}>  $keys */
    private static function pick(array $keys, ?string $kid): ?Key
    {
        $candidates = $kid === null ? $keys : array_values(array_filter($keys, fn (array $key) => $key['kid'] === $kid));

        return count($candidates) === 1 ? $candidates[0]['key'] : null;
    }

    /**
     * @return array<mixed>
     *
     * @throws UnusableJwks for an answer that's no JWKS of ours: too big, at a special-use address, a redirect, or holding a secret
     * @throws JwksUnavailable for no answer, or another one than 200
     */
    private function fetch(string $uri): array
    {
        $connection = new PublicConnection($this->https->applies());
        $tooBig = false;

        try {
            $response = $this->http->acceptJson()->timeout(self::TIMEOUT)->withoutRedirecting()
                // curl stops reading once the body announces or reaches more than the limit (Guzzle aborts when this answers true),
                // as sent: it never inflates the answer, so a small compressed one can't grow past it. Asked for as it is (identity),
                // so a server that would compress sends it plain; one that compresses anyway sends what isn't JSON as sent, and is refused.
                ->withHeaders(['Accept-Encoding' => 'identity'])
                ->withOptions(['decode_content' => false, 'progress' => function (int $expected, int $received) use (&$tooBig): bool {
                    return $tooBig = $expected > self::MAX_BYTES || $received > self::MAX_BYTES;
                }])
                ->withOptions($connection->options())
                ->when($this->config->get('lanyard.ca_bundle'), fn ($request, string $ca) => $request->withOptions(['verify' => $ca]))
                ->get($uri);
        } catch (ConnectionException|RequestException $exception) {
            throw match (true) {
                $tooBig => new UnusableJwks("The JWKS at {$uri} is over ".self::MAX_BYTES.' bytes.', previous: $exception),
                $connection->wasRefused() => new UnusableJwks("The JWKS at {$uri} couldn't be fetched: {$connection->refusal()->getMessage()}", previous: $exception),
                default => new JwksUnavailable("The JWKS at {$uri} couldn't be fetched: {$exception->getMessage()}", previous: $exception),
            };
        }

        if ($response->redirect()) {
            throw new UnusableJwks("The JWKS at {$uri} couldn't be fetched: it answered {$response->status()}, not 200 (redirects aren't followed).");
        }

        if ($response->status() !== 200) {
            throw new JwksUnavailable("The JWKS at {$uri} couldn't be fetched: it answered {$response->status()}, not 200.");
        }

        $body = $response->body();

        if (strlen($body) > self::MAX_BYTES) {
            throw new UnusableJwks("The JWKS at {$uri} is over ".self::MAX_BYTES.' bytes.');
        }

        $jwks = self::decode($body);
        self::keys($jwks);

        return $jwks;
    }

    /** Per sender and URI, so a sender given another URI, or removed and added again, starts afresh. */
    private function cacheKey(SignalSender $sender, string $name): string
    {
        return "lanyard:signal-senders:{$sender->id}:".hash('sha256', (string) $sender->jwks_uri).":{$name}";
    }
}
