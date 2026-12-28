<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Lanyard\Access\Access;
use Lanyard\Assurance\AcrLevels;
use Lanyard\Assurance\AssuranceRequirement;
use Lanyard\Assurance\Minimums;
use Lanyard\Authorization\AuthenticationRequest;
use Lanyard\Authorization\AuthenticationRequests;
use Lanyard\Authorization\AuthorizationResponse;
use Lanyard\Authorization\SilentRequests;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Consent\Consents;
use Lanyard\Contracts\Assurance;
use Lanyard\Contracts\HostSessions;
use Lanyard\Contracts\People;
use Lanyard\Exceptions\CannotStepUp;
use Lanyard\Http\Interactions;
use Lanyard\Http\Responses\ConsentPage;
use Lanyard\Http\Responses\FullPageVisit;
use Lanyard\Http\Responses\NoAccessPage;
use Lanyard\Models\Client;
use Lanyard\OAuth\Entities\UserEntity;
use Lanyard\OAuth\Psr7;
use Lanyard\OAuth\Repositories\AuthCodeRepository;
use Lanyard\OAuth\Servers;
use Lanyard\Sessions\IdpSessions;
use Lanyard\Subjects\Subjects;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use LogicException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET {prefix}/authorize: OpenID Connect on league's authorization code
 * grant, and plain OAuth for an agent's token bound to a resource
 * (resource()). League checks the client, the redirect URI, the scopes and
 * PKCE; the rest of the request is read by AuthenticationRequest. The host
 * signs the person in (its guest redirect), Access says whether they may use
 * the client (and the resource's), and the host steps them up (Assurance)
 * for acr_values, max_age, prompt=login and the minimum levels
 * (requirement()). Then the person says yes when Consents says they
 * must (consent()), and the code goes.
 *
 * @internal
 */
final readonly class AuthorizeController
{
    /** Where the host's session keeps when prompt=login and max_age requests first arrived, by URL. */
    private const string ARRIVALS = 'lanyard.arrived';

    /** How long it remembers one. */
    private const int ARRIVAL_TTL = 600;

    /** How many it remembers at most: the latest. */
    private const int MOST_ARRIVALS = 10;

    private const string NO_ACCESS = 'The signed-in person may not use this app.';

    private const string SOMEONE_ELSE = 'Someone else is signed in: the person this request is for has to sign in.';

    /** The same whatever kept the host from stepping up: it says nothing about the person's account. */
    private const string CANNOT_STEP_UP = 'The person could not be verified as this request asks.';

    /**
     * Services that hold nothing a test swaps come in here, and so does
     * Assurance: Laravel skips an action parameter whose type an earlier
     * argument already satisfies, and one host class may be both Assurance
     * and HostSessions. IdpSessions, the host's sessions and the no-access
     * page (through AccessRequests), which hold the events dispatcher, and
     * the logger come through the action (docs/dependency-injection.md,
     * section 1).
     */
    public function __construct(
        private Clients $clients,
        private Resources $resources,
        private Access $access,
        private Minimums $minimums,
        private Assurance $assurance,
        private People $people,
        private Subjects $subjects,
        private AuthenticationRequests $authenticationRequests,
        private AuthorizationResponse $authorizationResponse,
        private SilentRequests $silent,
        private Factory $auth,
        private Repository $config,
        private ClockInterface $clock,
        private ResponseFactory $responses,
        private Consents $consents,
        private ConsentPage $consentPage,
        private Interactions $interactions,
        private UrlGenerator $urls,
    ) {}

    public function __invoke(Request $request, Servers $servers, HostSessions $hostSessions, IdpSessions $idpSessions, NoAccessPage $noAccessPage, LoggerInterface $log): Response
    {
        // A host's Inertia page (a login form) comes back here through
        // redirect()->intended(). Its XHR can't follow the redirect on to
        // the client's site, so make it a full page load.
        if ($request->hasHeader('X-Inertia')) {
            return FullPageVisit::to($request->fullUrl());
        }

        // Until the redirect URI is known to be the client's, errors are
        // shown here, not sent there. Without a signing key there is no
        // server to check it (Servers::authorization()).
        try {
            $server = $servers->authorization($request);
        } catch (OAuthServerException) {
            return $this->noSigningKey($request);
        }

        $authRequest = Psr7::orOAuthError(fn () => $server->validateAuthorizationRequest(Psr7::request($request)));

        if (! $request->filled('redirect_uri')) {
            return $this->responses->json(['error' => 'invalid_request', 'error_description' => 'redirect_uri is required.'], 400);
        }

        $client = $this->clients->findFor($request, $authRequest->getClient()->getIdentifier()) ?? throw (new ModelNotFoundException)->setModel(Client::class);
        $resource = $this->resource($request, $authRequest, $client);
        $levels = AcrLevels::of($this->assurance);
        $oidc = $this->authenticationRequests->read($request, $authRequest, $client, $levels, forResource: $resource !== null);
        $guard = $this->auth->guard($this->config->get('lanyard.guard'));

        // Before any sign-in detour, so prompt=login counts that sign in.
        $verifiedSince = $this->verifiedSince($request, $oidc);

        if ($guard->guest()) {
            if ($oidc->isSilent()) {
                $this->silent->fail($authRequest, true, 'The user is not signed in.');
            }

            // To the host's sign-in page, and back here afterwards (url.intended).
            throw new AuthenticationException('Unauthenticated.', [$this->config->get('lanyard.guard')]);
        }

        $user = $guard->user() ?? throw new LogicException('A guard that is no guest has a user.');

        // A request that can show a page is refused at once, as before; a
        // silent one only at the end (hintsNameSomeoneElse()). The residual
        // is in docs/threat-model.md ("Where access is checked").
        if (! $oidc->isSilent() && ! $oidc->isFor($user, $client, $this->subjects)) {
            $this->authorizationResponse->fail($authRequest, 'login_required', self::SOMEONE_ELSE);
        }

        // The guard's user changed without a sign in (an impersonation, Auth::setUser()):
        // no step-up the host offers gives this browser a session to vouch for.
        $hostSession = $hostSessions->current($request);

        if ($hostSession === null) {
            $this->authorizationResponse->fail($authRequest, 'login_required', 'The host has no session of the signed-in person in this browser: they have to sign in again.');
        }

        $userId = (string) $user->getAuthIdentifier();

        if (! $this->access->mayUse($userId, $client)) {
            return $this->noAccess($request, $oidc, $authRequest, $client, $userId, $noAccessPage);
        }

        // An agent acts at the resource's app for the person, so they must
        // be allowed there too. Not the page:
        // its request form would ask for the agent's client.
        if ($resource !== null && ! $this->access->mayUse($userId, $resource['owner'])) {
            $this->authorizationResponse->fail($authRequest, 'access_denied', 'The signed-in person may not use the app this resource belongs to.');
        }

        $requirement = $this->requirement($oidc, $authRequest, $client, $resource['owner'] ?? null, $userId, $levels, $verifiedSince, $log);
        $stepUp = $this->stepUp($request, $oidc, $authRequest, $requirement);

        if ($stepUp !== null) {
            return $stepUp;
        }

        $consent = $this->consent($request, $oidc, $authRequest, $client, $userId, $resource);

        if ($consent !== null) {
            return $consent;
        }

        if ($this->hintsNameSomeoneElse($oidc, $authRequest, $user, $client, $userId, $resource['uri'] ?? null)) {
            $this->authorizationResponse->fail($authRequest, 'login_required', self::SOMEONE_ELSE);
        }

        $request->session()->forget(self::ARRIVALS.'.'.$this->arrivalKey($request));

        $context = $this->assurance->context($request, $requirement);

        // Read back at the token endpoint, from the code (AuthCodeRepository).
        $request->attributes->set(AuthCodeRepository::CONTEXT, [
            'acr' => $oidc->acrFor($context->acr),
            // The session's own, which every minimum was met at (Redemptions).
            'level' => $context->acr,
            'amr' => $context->amr,
            'auth_time' => $context->authTime,
            'session' => $idpSessions->of($hostSession),
            'nonce' => $oidc->nonce,
            'claims' => $oidc->claims->toArray(),
        ]);
        $request->attributes->set(AuthCodeRepository::RESOURCE, $resource['uri'] ?? null);

        $authRequest->setUser(new UserEntity($user));
        $authRequest->setAuthorizationApproved(true);

        return $this->authorizationResponse->code(Psr7::orOAuthError(
            fn () => $server->completeAuthorizationRequest($authRequest, Psr7::response())
        ));
    }

    /**
     * Whether a silent request names someone other than the signed-in
     * person: by id_token_hint or the claims parameter's sub
     * (AuthenticationRequest::isFor()), or by login_hint
     * (loginHintNames()). Asked only where a code would otherwise go, once
     * access, step-up and consent have passed, so nothing before says who
     * the client's hints name: a client the person withdrew consent from or
     * lost access to can't tell which of its former users is visiting, and
     * one they never allowed can't test an address. OIDC Core 3.1.2.1 asks
     * for an error, not which comes first. The login_hint is held to the
     * scopes the code will carry: those asked for that the client is
     * registered for (ScopeRepository::finalizeScopes()), and at a third
     * party those the person allowed as well.
     */
    private function hintsNameSomeoneElse(AuthenticationRequest $oidc, AuthorizationRequestInterface $authRequest, Authenticatable $user, Client $client, string $userId, ?string $resource): bool
    {
        if (! $oidc->isSilent()) {
            return false;
        }

        $scopes = array_values(array_filter(AuthCodeRepository::scopeNames($authRequest->getScopes()), $client->hasScope(...)));

        if (Consents::isThirdParty($client)) {
            $scopes = array_values(array_intersect($scopes, $this->consents->remembered($userId, $client, $resource)));
        }

        return ! $oidc->isFor($user, $client, $this->subjects) || ! $oidc->loginHintNames($user, $this->people, $scopes);
    }

    /**
     * For someone who may not use the client, before any step-up or
     * enrollment for it: a silent request gets access_denied, any other the
     * no-access page, whose way back sends the client the same error.
     */
    private function noAccess(Request $request, AuthenticationRequest $oidc, AuthorizationRequestInterface $authRequest, Client $client, string $userId, NoAccessPage $page): Response
    {
        if ($oidc->isSilent()) {
            $this->authorizationResponse->fail($authRequest, 'access_denied', self::NO_ACCESS);
        }

        return $page->show($request, $client, $userId, $this->authorizationResponse->errorUrl($authRequest, 'access_denied', self::NO_ACCESS));
    }

    /** The error page (lanyard.views.error, or the frontend's: Interactions), 500. */
    private function noSigningKey(Request $request): Response
    {
        $reason = 'This site can\'t sign you in to apps yet: it has no signing key.';

        if ($this->interactions->haveAFrontend()) {
            return $this->interactions->hand($request, Interactions::ERROR, ['reason' => $reason], status: 500);
        }

        return $this->responses->view($this->config->get('lanyard.views.error'), [
            'appName' => $this->config->get('app.name'),
            'homeUrl' => $this->urls->to('/'),
            'reason' => $reason,
        ], 500);
    }

    /**
     * The protected resource the request asks a token for (RFC 8707), with
     * the client that owns it, or null for a token for this provider itself:
     * one registered resource, given once as text, and only its scopes
     * besides openid, one of which the client is registered for. A
     * resource's scope without a resource is refused, so no token for this
     * provider carries it, and so is a client known by its metadata document
     * without one.
     *
     * @return array{uri: string, owner: Client}|null
     */
    private function resource(Request $request, AuthorizationRequestInterface $authRequest, Client $client): ?array
    {
        $resources = Resources::requested($request);
        $scopes = AuthCodeRepository::scopeNames($authRequest->getScopes());
        $resourceScopes = array_keys(Resources::SCOPES);

        // The consent page, its answer's key and the way back read the parsed
        // query (AccessRequestController::authorizeParameters()), this the
        // raw one: both have to name the same one resource, or none. PHP's
        // parsing strips a leading space from a name and cuts it at a NUL
        // byte, which the raw reading doesn't, and the page drops an array
        // (resource[]=), which the raw reading takes.
        if (count($resources) <= 1 && (AccessRequestController::authorizeParameters($request)['resource'] ?? null) !== ($resources[0] ?? null)) {
            $this->authorizationResponse->fail($authRequest, 'invalid_target', 'Give the resource (resource) once, as text.');
        }

        if ($resources === []) {
            // Anyone can publish a document on an allowed host: such an
            // agent gets tokens for a resource only, never for this provider.
            if ($client->metadata_document) {
                $this->authorizationResponse->fail($authRequest, 'invalid_target', 'A client known by its metadata document has to name the resource (resource) the token is for.');
            }

            if (array_intersect($scopes, $resourceScopes) !== []) {
                $this->authorizationResponse->fail($authRequest, 'invalid_target', 'Name the resource (resource) the token is for.');
            }

            return null;
        }

        if (count($resources) > 1) {
            $this->authorizationResponse->fail($authRequest, 'invalid_target', 'Ask for one resource at a time.');
        }

        $owner = $this->resources->owner($resources[0])
            ?? $this->authorizationResponse->fail($authRequest, 'invalid_target', 'The resource isn\'t one this provider issues tokens for.');

        if (array_diff($scopes, [...$resourceScopes, 'openid']) !== []) {
            $this->authorizationResponse->fail($authRequest, 'invalid_target', 'With a resource, ask only for its scopes ('.implode(' ', $resourceScopes).') and openid.');
        }

        if (array_filter($scopes, fn (string $scope) => in_array($scope, $resourceScopes, true) && $client->hasScope($scope)) === []) {
            $this->authorizationResponse->fail($authRequest, 'invalid_scope', 'Ask for the resource\'s scope ('.implode(' ', $resourceScopes).'), which the client has to be registered for.');
        }

        return ['uri' => $resources[0], 'owner' => $owner];
    }

    /**
     * The consent page when the person has to say yes first (Consents), null
     * when the code may go: always at a public client on this device, with
     * prompt=consent, and at a third party until they have allowed every scope
     * it asks for, per resource. Before the arrival is forgotten, so coming
     * back from the page doesn't count as a new arrival for prompt=login. A
     * silent request gets consent_required from a third party,
     * interaction_required from a first-party one. The answer
     * (ConsentController::decided()) is taken once: an approval remembers the
     * scopes, a denial is access_denied.
     *
     * @param  array{uri: string, owner: Client}|null  $resource
     */
    private function consent(Request $request, AuthenticationRequest $oidc, AuthorizationRequestInterface $authRequest, Client $client, string $userId, ?array $resource): ?Response
    {
        $scopes = AuthCodeRepository::scopeNames($authRequest->getScopes());
        $redirectUri = (string) $authRequest->getRedirectUri();
        $thirdParty = Consents::isThirdParty($client);
        $remembered = $this->consents->remembered($userId, $client, $resource['uri'] ?? null);
        $interact = Consents::mustInteract($client, $redirectUri);

        if (! $interact && ! $oidc->asksForConsent() && (! $thirdParty || array_diff($scopes, $remembered) === [])) {
            return null;
        }

        if ($oidc->isSilent() && $thirdParty) {
            $this->authorizationResponse->fail($authRequest, 'consent_required', 'The user has to consent at the provider first.');
        }

        if ($oidc->isSilent()) {
            $this->silent->fail($authRequest, false, 'The user has to confirm at the provider that they started this sign in.');
        }

        $decided = ConsentController::decided($request, $userId, $this->clock->now()->getTimestamp());

        if ($decided === false) {
            $this->authorizationResponse->fail($authRequest, 'access_denied', 'The user denied the request.');
        }

        if ($decided === true) {
            $this->consents->remember($userId, $client, $resource['uri'] ?? null, $scopes);

            return null;
        }

        return $this->consentPage->show($request, $client, $resource['owner'] ?? null, $scopes, $remembered, $redirectUri, continue: ! $thirdParty && ! $oidc->asksForConsent());
    }

    /**
     * What the session has to meet, built here alone: the level the request
     * asks for (or the weakest), raised to each minimum that applies, so the
     * strictest wins ("an app can ask for more than its policy, never for
     * less"), the resource's client's among them for an agent's token. A
     * minimum the host doesn't declare is refused with access_denied and
     * logged, never lowered: a stored one the host's levels no longer hold, or
     * a provider-wide one set to a level it never had. The ID token's acr still
     * answers what the request asked (AuthenticationRequest::acrFor()).
     */
    private function requirement(AuthenticationRequest $oidc, AuthorizationRequestInterface $authRequest, Client $client, ?Client $resourceOwner, string $userId, AcrLevels $levels, ?int $verifiedSince, LoggerInterface $log): AssuranceRequirement
    {
        $requirement = new AssuranceRequirement($oidc->acr ?? $levels->weakest(), $verifiedSince);

        foreach ($this->minimums->of($client, $userId, $resourceOwner) as $setting => $acr) {
            if (! in_array($acr, $levels->all(), true)) {
                $log->error("Lanyard refused a sign in to client {$client->id}: {$setting} is ".json_encode($acr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).', which isn\'t one of the levels the host declares ('.implode(', ', $levels->all()).').');
                $this->authorizationResponse->fail($authRequest, 'access_denied', $setting === Minimums::MINIMUM_ACR
                    ? 'The provider\'s minimum level (lanyard.minimum_acr) is one it doesn\'t offer: an operator has to correct it.'
                    : "Signing in to this app needs at least {$acr}, which this provider no longer offers.");
            }

            $requirement = $requirement->atLeast($acr, $levels);
        }

        return $requirement;
    }

    /**
     * The host's step-up page when the session falls short of the
     * requirement, null when it meets it. A step-up the host can't make
     * here is an authentication that failed, so the client gets
     * access_denied (OIDC Core 3.1.2.6). A silent request only asks, so the
     * host readies no page (nor anything to come back to) that it would
     * never show: the client gets login_required instead.
     */
    private function stepUp(Request $request, AuthenticationRequest $oidc, AuthorizationRequestInterface $authRequest, AssuranceRequirement $requirement): ?Response
    {
        if (! $oidc->isSilent()) {
            try {
                return $this->assurance->stepUp($request, $requirement);
            } catch (CannotStepUp) {
                $this->authorizationResponse->fail($authRequest, 'access_denied', self::CANNOT_STEP_UP);
            }
        }

        if (! $this->assurance->meets($request, $requirement)) {
            $this->silent->fail($authRequest, true, 'The user has to verify it is them again.');
        }

        return null;
    }

    /**
     * The moment the person must have verified at or after, as Keyring's
     * step-up docs count it, or null without a max_age or prompt=login.
     * prompt=login and max_age=0 ask for a verification made during this
     * request: since it first arrived. Any other max_age asks for one made
     * in the last max_age seconds, or during this request when that's
     * earlier, so a step-up slower than max_age isn't asked for again. A
     * silent request can't come back after verifying, so it arrives now,
     * and nothing remembers it.
     */
    private function verifiedSince(Request $request, AuthenticationRequest $oidc): ?int
    {
        $maxAge = $oidc->maxAge;

        if ($maxAge === null && ! $oidc->asksToSignInAgain()) {
            return null;
        }

        $now = $this->clock->now()->getTimestamp();
        $arrived = $oidc->isSilent() ? $now : $this->arrival($request, $now);

        if ($maxAge === null || $maxAge === 0 || $oidc->asksToSignInAgain()) {
            return $arrived;
        }

        return min($arrived, $now - $maxAge);
    }

    /** When this request first arrived, remembered with the latest others of the last ARRIVAL_TTL seconds. */
    private function arrival(Request $request, int $now): int
    {
        $key = $this->arrivalKey($request);

        $arrivals = array_filter(
            (array) $request->session()->get(self::ARRIVALS),
            fn (mixed $arrived) => is_int($arrived) && $arrived >= $now - self::ARRIVAL_TTL,
        );
        $arrivals[$key] ??= $now;

        $request->session()->put(self::ARRIVALS, array_slice($arrivals, -self::MOST_ARRIVALS, preserve_keys: true));

        return $arrivals[$key];
    }

    private function arrivalKey(Request $request): string
    {
        return hash('sha256', $request->fullUrl());
    }
}
