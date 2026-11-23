<?php

namespace Lanyard\Connect\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Lanyard\Connect\OidcClient;
use Lanyard\Connect\OidcClients;
use Lanyard\Connect\SsoSessions;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step-up by freshness: when the provider last verified this person longer
 * ago than allowed (lanyard-connect.max_age, or the route's own seconds:
 * RequireRecentVerification::class.':60'), send them back with max_age. The
 * callback checks the new auth_time itself (OidcClient::validateIdToken),
 * counting max_age from when they were sent at the latest, as the provider
 * does. So a verification slower than max_age still answers: the visit that
 * sent them gets through once on it, and the next one past max_age asks again.
 * A verification from before the provider said the session's assurance fell
 * (SsoSessions::forgetStepUp()) never counts.
 */
class RequireRecentVerification
{
    /** The visit this sent to the provider, and when: ['url' => …, 'at' => a Unix time]. */
    private const string SENT = 'oidc.step_up';

    public function __construct(
        private readonly OidcClients $clients,
        private readonly Repository $config,
        private readonly ClockInterface $clock,
        private readonly Redirector $redirector,
        private readonly UrlGenerator $urls,
        private readonly SsoSessions $sessions,
    ) {}

    public function handle(Request $request, Closure $next, ?string $maxAge = null): Response
    {
        $maxAge = (int) ($maxAge ?? $this->config->get('lanyard-connect.max_age', 300));
        $session = $request->session();
        $authTime = $session->get('oidc.claims.auth_time');
        $sent = $session->pull(self::SENT);
        $now = $this->clock->now()->getTimestamp();

        if (is_int($authTime) && $authTime >= $this->verifiedSince($request, $sent, $maxAge, $now) && ! $this->lapsedSince($session, $authTime)) {
            return $next($request);
        }

        $session->put(self::SENT, ['url' => $request->fullUrl(), 'at' => $now]);

        return $this->redirector->away($this->client($request)->beginSignIn(
            $this->urls->route('oidc.callback'),
            ['max_age' => $maxAge],
            intended: $request->fullUrl(),
        ));
    }

    /** Whether the provider said the session's assurance fell after this verification. */
    private function lapsedSince(Session $session, int $authTime): bool
    {
        $lapsedAt = $this->sessions->stepUpLapsedAt($session);

        return $lapsedAt !== null && $lapsedAt > $authTime;
    }

    /**
     * The oldest verification this visit takes: max_age seconds ago, or, for
     * the visit it sent to the provider, when it sent it (the provider's
     * leeway allowed) if that's earlier. The visit it sent is forgotten once
     * it comes, so it gets through once.
     */
    private function verifiedSince(Request $request, mixed $sent, int $maxAge, int $now): int
    {
        if (! $this->isTheVisitItSent($request, $sent, $now)) {
            return $now - $maxAge;
        }

        return min($now - $maxAge, $sent['at'] - $this->client($request)->provider->leeway);
    }

    /**
     * Whether the remembered visit is this one, sent while the sign in it
     * started could still finish.
     *
     * @phpstan-assert-if-true array{url: string, at: int} $sent
     */
    private function isTheVisitItSent(Request $request, mixed $sent, int $now): bool
    {
        return is_array($sent)
            && $sent['url'] === $request->fullUrl()
            && $sent['at'] > $now - OidcClient::FLOW_TTL;
    }

    private function client(Request $request): OidcClient
    {
        return $this->clients->for($request->session()->get('oidc.provider'));
    }
}
