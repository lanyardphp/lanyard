<?php

namespace Lanyard\Connect;

use Illuminate\Contracts\Cache\Factory as Caches;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Clock\ClockInterface;

/**
 * Agents' access tokens as the provider's introspection endpoint describes
 * them to this app. An active answer is reused for at most CACHE_TTL seconds
 * and never past the token's exp, in the app's cache store (so it holds
 * across Octane's requests and between servers), keyed by the token's
 * SHA-256: the cache never holds a token. An inactive answer isn't kept.
 *
 * @internal
 */
final readonly class AgentTokens
{
    public const int CACHE_TTL = 30;

    private const string PREFIX = 'lanyard-connect.agents.';

    private const string ANYONE = self::PREFIX.'generation';

    public function __construct(
        private Caches $caches,
        private ClockInterface $clock,
    ) {}

    /** @return array<string, mixed> the provider's answer (active, sub, aud, scope, exp, …) */
    public function introspect(OidcClient $oidc, string $token): array
    {
        $key = self::key($token);
        $cached = $this->cache()->get($key);

        if (is_array($cached) && ($cached['generation'] ?? null) === $this->generation(self::generationKey($oidc->provider, $cached['claims']['sub']))) {
            return $cached['claims'];
        }

        $forgetsBefore = $this->generation(self::ANYONE);
        $claims = $oidc->introspect($token);
        $ttl = min(self::CACHE_TTL, (is_int($claims['exp'] ?? null) ? $claims['exp'] : 0) - $this->now());

        if (($claims['active'] ?? false) === true && is_string($claims['sub'] ?? null) && $ttl > 0) {
            $generation = $this->generation(self::generationKey($oidc->provider, $claims['sub']));

            // Someone was forgotten while the provider answered, perhaps this person after it made the answer: it isn't kept.
            if ($this->generation(self::ANYONE) === $forgetsBefore) {
                $this->cache()->put($key, ['claims' => $claims, 'generation' => $generation], $ttl);
            }
        }

        return $claims;
    }

    /**
     * Ask the provider again about every token of this person whose answer
     * is cached: for a security event about them (the SSF receiver calls
     * this). A per-person generation counter, not a list of their tokens:
     * each cached answer holds its person's generation, and one from an
     * older generation is dropped when read. A second counter, for anyone,
     * keeps an answer that was on its way meanwhile out of the cache:
     * it goes up first here, and introspect() reads it last.
     */
    public function forget(Provider $provider, string $sub): void
    {
        $this->increment(self::ANYONE);
        $this->increment(self::generationKey($provider, $sub));
    }

    /**
     * A counter outlives every answer that holds it. A new one starts at
     * random, so one that expired and starts again can't climb back to a
     * generation an answer still holds; an expired one drops them all.
     */
    private function increment(string $counter): void
    {
        $this->cache()->add($counter, random_int(1, PHP_INT_MAX >> 1), 2 * self::CACHE_TTL);
        $this->cache()->increment($counter);
    }

    /** A counter's generation: 0 while nothing was forgotten lately. */
    private function generation(string $counter): int
    {
        $generation = $this->cache()->get($counter);

        // Redis keeps an incremented number as its digits.
        return is_numeric($generation) ? (int) $generation : 0;
    }

    public static function key(string $token): string
    {
        return self::PREFIX.hash('sha256', $token);
    }

    private static function generationKey(Provider $provider, string $sub): string
    {
        return self::PREFIX.'generation.'.hash('sha256', $provider->issuer."\n".$sub);
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    /** The app's default cache store, as it is configured now. */
    private function cache(): Cache
    {
        return $this->caches->store();
    }
}
