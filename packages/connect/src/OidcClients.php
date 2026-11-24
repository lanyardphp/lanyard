<?php

namespace Lanyard\Connect;

use Illuminate\Contracts\Cache\Factory as Caches;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Session\SessionManager;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/** The OidcClient of each provider, and the sign ins this browser started with any of them. */
final readonly class OidcClients
{
    public function __construct(
        private Providers $providers,
        private Caches $caches,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private Http $http,
        private SessionManager $sessions,
        private HttpsRequirement $https,
    ) {}

    /** The client for a provider in config/lanyard-connect.php; the default one without a name. */
    public function for(?string $provider = null): OidcClient
    {
        return new OidcClient($this->providers->named($provider), $this->caches, $this->clock, $this->log, $this->http, $this->sessions, $this->https);
    }

    /**
     * The flow a callback's state belongs to, whichever provider it went to,
     * taken out of the session so it can't be used twice. Null for a state
     * this browser never started.
     *
     * @return array<string, mixed>|null
     */
    public function takeFlow(Session $session, string $state): ?array
    {
        if ($state === '') {
            return null;
        }

        $flows = OidcClient::flows($session);
        $flow = $flows[$state] ?? null;
        unset($flows[$state]);
        $session->put('oidc.flows', $flows);

        return $flow !== null && $flow['started_at'] > $this->clock->now()->getTimestamp() - OidcClient::FLOW_TTL ? $flow : null;
    }
}
