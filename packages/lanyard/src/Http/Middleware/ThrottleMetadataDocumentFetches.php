<?php

namespace Lanyard\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Lanyard\Clients\Clients;
use Lanyard\Clients\MetadataDocumentFetches;
use Lanyard\Http\Interactions;
use Symfony\Component\HttpFoundation\Response;

/**
 * At authorize and logout (and logout's confirmation) anyone can name a
 * client without authenticating. The fetches of metadata documents those
 * requests make count against their address where they happen
 * (Clients::findFor(), MetadataDocumentFetches); this only answers the
 * browser better once the address is over that limit: a request naming a
 * client find() would fetch (Clients::fetchesOnFind()) gets the error page
 * saying so (429, Retry-After) instead of the page for an unknown client.
 * The client is looked for where the controllers read it: league's query
 * string at authorize, the input (query, form or JSON body) at logout. A
 * client only an ID token hint names isn't, but past the limit nothing is
 * fetched for it either. The POST forms of both endpoints arrive here as
 * their GET. With a frontend of the host's own (Interactions), the page is
 * its error page.
 *
 * @internal
 */
final readonly class ThrottleMetadataDocumentFetches
{
    public function __construct(
        private Clients $clients,
        private MetadataDocumentFetches $fetches,
        private Repository $config,
        private ResponseFactory $responses,
        private UrlGenerator $urls,
        private Interactions $interactions,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $named = array_filter(array_unique([$request->query('client_id'), $request->input('client_id')], SORT_REGULAR), is_string(...));
        $fetches = array_filter($named, $this->clients->fetchesOnFind(...));

        if ($fetches === [] || ($seconds = $this->fetches->exhausted($request->ip())) === null) {
            return $next($request);
        }

        $reason = "Too many sign-in requests from your network for apps this site has to look up first. Try again in {$seconds} seconds.";

        if ($this->interactions->haveAFrontend()) {
            return $this->interactions->hand($request, Interactions::ERROR, ['reason' => $reason], status: 429);
        }

        return $this->responses->view($this->config->get('lanyard.views.error'), [
            'appName' => $this->config->get('app.name'),
            'homeUrl' => $this->urls->to('/'),
            'reason' => $reason,
        ], 429, ['Retry-After' => $seconds]);
    }
}
