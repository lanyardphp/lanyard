<?php

namespace Lanyard\Clients;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;

/**
 * The metadata documents a request that hasn't authenticated makes the IdP
 * fetch, counted against its address where the fetch happens
 * (Clients::findFor()), whichever parameter, body or hint named the
 * client: anyone can name one, and a document that can't be fetched is
 * never kept. Past
 * lanyard.rate_limits.metadata_document_fetches_per_address_per_minute
 * nothing more is fetched for that address until the minute is up.
 *
 * ponytail: per address; many addresses still make a fetch each. A per-URL
 * negative cache would break the rule that errors are never cached.
 */
final readonly class MetadataDocumentFetches
{
    /** When a host's published rate_limits array, which replaces the package's whole, leaves the key out. */
    private const int PER_ADDRESS_PER_MINUTE = 30;

    public function __construct(private RateLimiter $limiter, private Repository $config) {}

    /**
     * Whether the request may make the IdP fetch one more document now,
     * counting it either way: counted first, then compared, so requests in
     * parallel can't all pass one check before any is counted.
     */
    public function take(Request $request): bool
    {
        return $this->limiter->hit(self::key($request)) <= $this->limit();
    }

    /** Seconds until the request's address may fetch again, or null while it may. */
    public function exhausted(Request $request): ?int
    {
        $key = self::key($request);

        return $this->limiter->tooManyAttempts($key, $this->limit()) ? $this->limiter->availableIn($key) : null;
    }

    private function limit(): int
    {
        return (int) $this->config->get('lanyard.rate_limits.metadata_document_fetches_per_address_per_minute', self::PER_ADDRESS_PER_MINUTE);
    }

    private static function key(Request $request): string
    {
        return 'lanyard-metadata-documents|'.$request->ip();
    }
}
