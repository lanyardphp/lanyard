<?php

namespace Lanyard\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Lanyard\Clients\Clients;
use Symfony\Component\HttpFoundation\Response;

/**
 * At authorize and logout anyone can name a client without authenticating,
 * and a metadata document that can't be fetched is never kept (handoff 4,
 * C5). So a request there that makes the IdP fetch one (an allowed URL not
 * stored, or past its lifetime: Clients::fetchesOnFind()) counts against
 * its address, and past
 * lanyard.rate_limits.metadata_document_fetches_per_address_per_minute the
 * browser gets the error page saying so (429, Retry-After) and nothing is
 * fetched. Requests for any other client aren't counted. The POST forms of
 * both endpoints arrive here as their GET.
 *
 * ponytail: per address; many addresses still make a fetch each. A per-URL
 * negative cache would break C5's "errors never cached".
 */
final readonly class ThrottleMetadataDocumentFetches
{
    /** When a host's published rate_limits array, which replaces the package's whole, leaves the key out. */
    private const int FETCHES_PER_ADDRESS_PER_MINUTE = 30;

    public function __construct(
        private Clients $clients,
        private RateLimiter $limiter,
        private Repository $config,
        private ResponseFactory $responses,
        private UrlGenerator $urls,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $clientId = $request->query('client_id');

        if (! is_string($clientId) || ! $this->clients->fetchesOnFind($clientId)) {
            return $next($request);
        }

        $key = 'lanyard-metadata-documents|'.$request->ip();
        $limit = $this->config->get('lanyard.rate_limits.metadata_document_fetches_per_address_per_minute', self::FETCHES_PER_ADDRESS_PER_MINUTE);

        if ($this->limiter->tooManyAttempts($key, $limit)) {
            $seconds = $this->limiter->availableIn($key);

            return $this->responses->view($this->config->get('lanyard.views.error'), [
                'appName' => $this->config->get('app.name'),
                'homeUrl' => $this->urls->to('/'),
                'reason' => "Too many sign-in requests from your network for apps this site has to look up first. Try again in {$seconds} seconds.",
            ], 429, ['Retry-After' => $seconds]);
        }

        $this->limiter->hit($key);

        return $next($request);
    }
}
