<?php

namespace Lanyard\Connect;

use Illuminate\Contracts\Cache\Factory as Caches;
use Illuminate\Contracts\Routing\UrlGenerator;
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
        private UrlGenerator $urls,
    ) {}

    /** The client for a provider in config/lanyard-connect.php; the default one without a name. */
    public function for(?string $provider = null): OidcClient
    {
        return new OidcClient($this->providers->named($provider), $this->caches, $this->clock, $this->log, $this->http, $this->sessions, $this->https);
    }

    /**
     * The provider's own redirect URI, the oidc.callback route: the route's
     * path alone in an app with one provider, and with the provider's name
     * after it (the default one's too) in an app with more.
     */
    public function callbackUrl(OidcClient $oidc): string
    {
        $segment = $this->callbackSegment($oidc->provider->name);

        return $this->urls->route('oidc.callback', $segment === null ? [] : ['provider' => $segment]);
    }

    /**
     * The provider segment of this provider's redirect URI: none in an app
     * with one provider, its name in an app with more. Every entry under
     * providers counts, complete or not, so a provider's URI never moves
     * because another one's settings went missing. The callback takes
     * an answer only at the redirect URI of the provider its sign in went to
     * (SignInController::callback), so a provider that sends no iss can't
     * have its answer redeemed at another configured provider, as long as
     * it has only its own redirect URI registered (OAuth 2.0 Security BCP
     * 4.4.2).
     */
    public function callbackSegment(string $provider): ?string
    {
        return count($this->providers->names()) > 1 ? $provider : null;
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
