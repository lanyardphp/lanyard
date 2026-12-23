<?php

namespace Lanyard\Connect;

use Closure;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Contracts\Cache\Factory as Caches;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * The relying party's side of OpenID Connect with one provider:
 * authorization code flow with PKCE (S256), state and nonce,
 * client_secret_basic at the token endpoint, and complete validation of
 * every token the provider signs (RS256 only, whatever the profile).
 * Endpoints come from the provider's discovery document, https outside
 * local and testing as the issuer is, no call follows a redirect, and no
 * answer is read past MAX_BYTES (the directory API's past API_MAX_BYTES)
 * or inflated.
 * Built by OidcClients.
 */
class OidcClient
{
    public const string BACKCHANNEL_LOGOUT_EVENT = 'http://schemas.openid.net/event/backchannel-logout';

    /** A pushed SET issued longer ago than this is refused: SETs have no exp (SSF 4.1.7). */
    public const int MAX_SECURITY_EVENT_AGE = 86400;

    /** How long a provider's SSF configuration that couldn't be fetched isn't asked for again, in seconds. */
    private const int SSF_CONFIGURATION_RETRY = 60;

    /** What a client credentials token asks for: Lanyard's directory. */
    private const string API_SCOPES = 'directory.read directory.invite';

    /**
     * The most of an answer read from the provider (discovery, the SSF
     * configuration, its keys, the token, userinfo and introspection
     * endpoints), in bytes as sent; the directory API's has API_MAX_BYTES.
     */
    public const int MAX_BYTES = 65536;

    /** The most of an answer read from the provider's API (the directory), in bytes as sent: a lookup's people. */
    public const int API_MAX_BYTES = 2097152;

    /** How long a started sign in may take before its state is refused. */
    public const int FLOW_TTL = 600;

    /** At most this many sign ins in flight per browser session. */
    private const int MAX_FLOWS = 5;

    /** How long a provider that couldn't be reached isn't asked again, in seconds. */
    private const int UNREACHABLE_FOR = 15;

    private const string UNREACHABLE = 'The identity provider can’t be reached.';

    /** @internal OidcClients::for() builds it */
    public function __construct(
        public readonly Provider $provider,
        private readonly Caches $caches,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $log,
        private readonly Http $http,
        private readonly SessionManager $sessions,
        private readonly HttpsRequirement $https,
    ) {}

    public function clientId(): string
    {
        return $this->provider->clientId;
    }

    /**
     * The provider's discovery document. It has to name exactly the
     * configured issuer, or nothing from it is trusted.
     *
     * @return array<string, mixed>
     */
    public function discovery(): array
    {
        return $this->cache()->remember($this->cacheKey('discovery'), $this->provider->cacheTtl, function () {
            $document = $this->published(rtrim($this->provider->issuer, '/').'/.well-known/openid-configuration');

            if (! is_array($document) || ($document['issuer'] ?? null) !== $this->provider->issuer) {
                throw new ProviderUnavailable('The discovery document names a different issuer.');
            }

            return $document;
        });
    }

    /** An endpoint the discovery document names: https outside local and testing, as the issuer is. */
    public function endpoint(string $name): string
    {
        return $this->httpsUrl($this->discovery()[$name] ?? null, $name)
            ?? throw new ProviderUnavailable("The identity provider has no {$name}.");
    }

    /**
     * Where the browser goes to end the provider's session (RP-Initiated
     * Logout 1.0), or null when it names none, or one that isn't https
     * outside local and testing: the ID token goes there as a hint, so it
     * isn't sent in cleartext, and only the local half of a sign out
     * happens.
     */
    public function endSessionEndpoint(): ?string
    {
        $url = $this->discovery()['end_session_endpoint'] ?? null;

        try {
            return $this->httpsUrl($url, 'end_session_endpoint');
        } catch (ProviderUnavailable $exception) {
            $this->log->warning('The identity provider\'s end_session_endpoint isn\'t https, so it isn\'t told of the sign out.', ['provider' => $this->provider->name, 'reason' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * A URL a provider's document names as $what: null when it names none
     * (anything but a non-empty string), and ProviderUnavailable, naming
     * the provider and the URL, when it isn't https outside local and
     * testing.
     */
    private function httpsUrl(mixed $url, string $what): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }

        if (! $this->https->allows($url)) {
            throw new ProviderUnavailable("The identity provider [{$this->provider->name}]'s {$what} isn't https: ".self::shown($url).'.');
        }

        return $url;
    }

    /**
     * A URL as an error message shows it, to the browser too: its scheme,
     * host, port and path, without the user info, query or fragment, which
     * could hold a credential.
     */
    private static function shown(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            return '(not a URL)';
        }

        return (isset($parts['scheme']) ? $parts['scheme'].'://' : '//').$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '');
    }

    /**
     * The provider's Shared Signals configuration (SSF 1.0 section 7.2), at
     * the well-known segment inserted before the issuer's path. It has to
     * name exactly the configured issuer. Fetched at most once a minute
     * until it answers, and apart from discovery: a provider without one
     * still counts as up for signing in, whatever is posted to the receiver.
     *
     * @return array<string, mixed>
     */
    public function ssfConfiguration(): array
    {
        $cache = $this->cache();
        $document = $cache->get($this->cacheKey('ssf-configuration'));

        if (is_array($document)) {
            return $document;
        }

        if (! $cache->add($this->cacheKey('ssf-configuration-fetched'), true, self::SSF_CONFIGURATION_RETRY)) {
            throw new ProviderUnreachable('The identity provider’s SSF configuration couldn’t be fetched a moment ago.');
        }

        $url = (string) preg_replace('#^(https?://[^/]+)#', '$1/.well-known/ssf-configuration', rtrim($this->provider->issuer, '/'));
        $document = $this->reaching(fn () => self::notRedirected($this->capped()->timeout(5)->get($url))->throw()->json());

        if (! is_array($document) || ($document['issuer'] ?? null) !== $this->provider->issuer) {
            throw new ProviderUnavailable('The SSF configuration names a different issuer.');
        }

        if ($this->httpsUrl($document['jwks_uri'] ?? null, 'jwks_uri in its SSF configuration') === null) {
            throw new ProviderUnavailable('The SSF configuration has no jwks_uri.');
        }

        $cache->put($this->cacheKey('ssf-configuration'), $document, $this->provider->cacheTtl);

        return $document;
    }

    /**
     * Start a sign in: remember the state, nonce and PKCE verifier in this
     * browser's session, and return where to send the browser.
     *
     * @param  array<string, string|int>  $parameters  extra authorize parameters (prompt, max_age, acr_values)
     * @param  string|null  $linkTo  the signed-in user's ID, when they connect their SSO identity to their account
     * @param  string|null  $domain  the SSO domain an email-first sign in is for, which the provider has to vouch for
     */
    public function beginSignIn(string $redirectUri, array $parameters = [], ?string $intended = null, ?string $linkTo = null, ?string $domain = null): string
    {
        $state = Str::random(43);
        $nonce = Str::random(43);
        $verifier = Str::random(64);

        $session = $this->sessions->driver();
        $now = $this->clock->now()->getTimestamp();

        $flows = collect(self::flows($session))
            ->filter(fn (array $flow) => $flow['started_at'] > $now - self::FLOW_TTL)
            ->take(-(self::MAX_FLOWS - 1))
            ->put($state, [
                'provider' => $this->provider->name,
                'nonce' => $nonce,
                'verifier' => $verifier,
                'redirect_uri' => $redirectUri,
                'max_age' => isset($parameters['max_age']) ? (int) $parameters['max_age'] : null,
                'prompt' => $parameters['prompt'] ?? null,
                'intended' => $intended,
                'link_to' => $linkTo,
                'domain' => $domain,
                'started_at' => $now,
            ]);

        $session->put('oidc.flows', $flows->all());

        return $this->endpoint('authorization_endpoint').'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $this->provider->clientId,
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', $this->provider->scopes),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::base64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string, array<string, mixed>> the sign ins this browser has in flight, by state */
    public static function flows(Session $session): array
    {
        return $session->get('oidc.flows', []);
    }

    /**
     * Whether an authorization response, a code or an error, came from the
     * provider (RFC 9207 2.4): its iss names exactly the issuer, or it has
     * none and the provider doesn't say it sends one. A wrong iss is always
     * refused, whatever the provider says about sending one.
     */
    public function isFromTheIssuer(mixed $iss): bool
    {
        if ($iss === null) {
            return ($this->discovery()['authorization_response_iss_parameter_supported'] ?? false) !== true;
        }

        return $iss === $this->provider->issuer;
    }

    /**
     * Swap the code for tokens, validate the ID token against the flow, and
     * read the person's claims from userinfo: with an access token, that's
     * where the claims the scopes ask for come from (OIDC Core 5.4). The acr
     * comes back as this app names it.
     *
     * @param  array<string, mixed>  $flow
     * @return array{claims: array<string, mixed>, id_token: string}
     */
    public function finishSignIn(array $flow, string $code): array
    {
        $response = $this->reaching(fn () => $this->tokenRequest()->post($this->endpoint('token_endpoint'), [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $flow['redirect_uri'],
            'code_verifier' => $flow['verifier'],
        ]));

        if (! $response->successful() || ! is_string($idToken = $response->json('id_token')) || ! is_string($accessToken = $response->json('access_token'))) {
            throw new InvalidToken('The IdP refused the code: '.($response->json('error') ?? $response->status()));
        }

        $claims = $this->validateIdToken($idToken, $flow['nonce'], $flow['max_age'], $flow['started_at']);

        return [
            'claims' => [
                ...$this->userinfo($accessToken, $claims['sub']),
                ...$claims,
                'acr' => $this->provider->acr($claims['acr'] ?? null),
            ],
            'id_token' => $idToken,
        ];
    }

    /**
     * Userinfo's claims, only ever about the subject of the ID token: "if
     * they do not match, the UserInfo Response values MUST NOT be used"
     * (OIDC Core 5.3.2). A rate-limited userinfo leaves the ID token's
     * claims, which already prove who signed in.
     *
     * @return array<string, mixed>
     */
    private function userinfo(string $accessToken, string $sub): array
    {
        $response = $this->reaching(fn () => $this->capped()->timeout(10)->withToken($accessToken)->get($this->endpoint('userinfo_endpoint')));
        $claims = $response->json();

        if ($response->tooManyRequests()) {
            $this->log->notice('Userinfo answered 429: signed in with the ID token\'s claims alone.', ['provider' => $this->provider->name]);

            return [];
        }

        if (! $response->successful() || ! is_array($claims)) {
            throw new InvalidToken('The IdP refused the access token at userinfo: '.$response->status());
        }

        if (($claims['sub'] ?? null) !== $sub) {
            throw new InvalidToken('Userinfo is about someone else.');
        }

        return $claims;
    }

    /**
     * OIDC Core 3.1.3.7: signature (RS256 only, from the provider's keys),
     * iss, aud (and azp), exp, iat, nonce, and auth_time when max_age was
     * asked for. The provider is never trusted to have honoured max_age. The
     * lanyard profile also wants a sid, which back-channel logout goes by.
     *
     * @param  int|null  $sentAt  when the browser was sent to ask for it (the flow's started_at)
     * @return array<string, mixed>
     */
    public function validateIdToken(string $jwt, string $nonce, ?int $maxAge = null, ?int $sentAt = null): array
    {
        [$header, $claims] = $this->decode($jwt);

        if (isset($header['typ']) && (! is_string($header['typ']) || strtoupper($header['typ']) !== 'JWT')) {
            throw new InvalidToken('Not an ID token.');
        }

        $this->assertIssuedForUs($claims);

        if (! isset($claims['nonce']) || ! is_string($claims['nonce']) || ! hash_equals($nonce, $claims['nonce'])) {
            throw new InvalidToken('The nonce does not match.');
        }

        if (! isset($claims['sub']) || ! is_string($claims['sub']) || $claims['sub'] === '') {
            throw new InvalidToken('No subject.');
        }

        $this->assertSessionId($claims, required: $this->provider->profile->requiresSid());

        if ($maxAge !== null) {
            $authTime = $claims['auth_time'] ?? null;

            if (! is_int($authTime) || $authTime < $this->verifiedSince($maxAge, $sentAt) - $this->provider->leeway) {
                throw new InvalidToken("The IdP did not verify you in the last {$maxAge} seconds.");
            }
        }

        return $claims;
    }

    /**
     * The oldest verification a max_age takes, counted as the provider
     * counts it: max_age seconds ago, or when the browser was sent to ask if
     * that's earlier, so a verification slower than max_age still answers.
     */
    private function verifiedSince(int $maxAge, ?int $sentAt): int
    {
        $since = $this->clock->now()->getTimestamp() - $maxAge;

        return $sentAt === null ? $since : min($since, $sentAt);
    }

    /**
     * OIDC Back-Channel Logout 1.0, 2.6: signature, iss, aud, iat, exp, the
     * logout event, sid or sub, no nonce, and a jti. The standard profile
     * also takes a token without typ, and without exp when the provider is
     * let off it.
     *
     * @return array<string, mixed>
     */
    public function validateLogoutToken(string $jwt): array
    {
        [$header, $claims] = $this->decode($jwt);

        $type = $header['typ'] ?? null;
        $typed = is_string($type) && strtolower($type) === 'logout+jwt';

        if (! $typed && ($type !== null || $this->provider->profile->requiresTypedLogoutTokens())) {
            throw new InvalidToken('Not a logout token.');
        }

        $this->assertIssuedForUs($claims, requireExpiry: $this->provider->requiresLogoutTokenExp());

        if (! is_array($claims['events'] ?? null) || ! is_array($claims['events'][self::BACKCHANNEL_LOGOUT_EVENT] ?? null)) {
            throw new InvalidToken('No back-channel logout event.');
        }

        if (array_key_exists('nonce', $claims)) {
            throw new InvalidToken('A logout token must not have a nonce.');
        }

        $this->assertSessionId($claims, required: false);
        $sub = $claims['sub'] ?? null;

        if (! isset($claims['sid']) && (! is_string($sub) || $sub === '')) {
            throw new InvalidToken('Neither sid nor sub.');
        }

        if (! is_string($claims['jti'] ?? null) || $claims['jti'] === '') {
            throw new InvalidToken('No jti.');
        }

        return $claims;
    }

    /**
     * A Security Event Token the provider pushed (RFC 8935, SSF 4.1): typed
     * secevent+jwt, signed RS256 with a key from the SSF configuration's
     * jwks_uri, issued by the provider for this client alone, without sub or
     * exp, with a jti, issued in the last 24 hours, one event and a sub_id.
     * A redelivered SET is valid again: the receiver answers it as it did
     * the first time (RFC 8935 2), and acting twice is harmless.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidSecurityEvent with RFC 8935 2.4's error code
     */
    public function validateSecurityEvent(string $jwt): array
    {
        self::assertTypedSecurityEvent(self::unverified($jwt)[0]);

        try {
            [, $claims] = $this->decode($jwt, $this->ssfConfiguration()['jwks_uri']);
        } catch (InvalidToken $exception) {
            $badTime = $exception->getPrevious() instanceof BeforeValidException || $exception->getPrevious() instanceof ExpiredException;

            throw new InvalidSecurityEvent($badTime ? 'invalid_request' : 'invalid_key', $exception->getMessage());
        }

        if (($claims['iss'] ?? null) !== $this->provider->issuer) {
            throw new InvalidSecurityEvent('invalid_issuer', 'Issued by someone else.');
        }

        if ((array) ($claims['aud'] ?? []) !== [$this->provider->clientId]) {
            throw new InvalidSecurityEvent('invalid_audience', 'Issued for another receiver.');
        }

        if (array_key_exists('sub', $claims) || array_key_exists('exp', $claims)) {
            throw new InvalidSecurityEvent('invalid_request', 'A security event token has neither sub nor exp.');
        }

        if (! is_string($claims['jti'] ?? null) || $claims['jti'] === '') {
            throw new InvalidSecurityEvent('invalid_request', 'No jti.');
        }

        if (! is_int($claims['iat'] ?? null) || $claims['iat'] < $this->clock->now()->getTimestamp() - self::MAX_SECURITY_EVENT_AGE) {
            throw new InvalidSecurityEvent('invalid_request', 'Issued too long ago.');
        }

        if (! is_array($claims['events'] ?? null) || count($claims['events']) !== 1 || ! is_array(reset($claims['events']))) {
            throw new InvalidSecurityEvent('invalid_request', 'Not exactly one event.');
        }

        if (! is_string($claims['sub_id']['format'] ?? null)) {
            throw new InvalidSecurityEvent('invalid_request', 'No subject.');
        }

        return $claims;
    }

    /**
     * The iss a security event token claims, unchecked: which provider's
     * keys to check it with. Empty when it claims none.
     *
     * @throws InvalidSecurityEvent when it isn't typed secevent+jwt
     */
    public static function claimedIssuer(string $jwt): string
    {
        [$header, $claims] = self::unverified($jwt);
        self::assertTypedSecurityEvent($header);

        return is_string($claims['iss'] ?? null) ? $claims['iss'] : '';
    }

    /** @param  array<string, mixed>  $header */
    private static function assertTypedSecurityEvent(array $header): void
    {
        $type = $header['typ'] ?? null;

        if (! is_string($type) || strtolower($type) !== 'secevent+jwt') {
            throw new InvalidSecurityEvent('invalid_request', 'Not a security event token.');
        }
    }

    /**
     * A token's header and claims, unchecked; empty when it isn't a JWT.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function unverified(string $jwt): array
    {
        $segments = explode('.', $jwt);

        if (count($segments) !== 3) {
            return [[], []];
        }

        $decode = fn (string $segment) => json_decode(JWT::urlsafeB64Decode($segment), true);
        [$header, $claims] = [$decode($segments[0]), $decode($segments[1])];

        return [is_array($header) ? $header : [], is_array($claims) ? $claims : []];
    }

    /**
     * Note that a valid logout token's logout is being carried out. False
     * when it was already: the provider sent it again as another token (a
     * Lanyard IdP signs one per attempt, with the delivery's jti), so a
     * delivery whose answer got lost can be answered 200 without acting
     * twice. The same token a second time is a replay, and refused.
     *
     * @param  array<string, mixed>  $claims  from validateLogoutToken()
     */
    public function recordLogout(array $claims, string $jwt): bool
    {
        $key = $this->logoutJtiKey($claims['jti']);
        $fingerprint = hash('sha256', $jwt);

        // Remembered until the token would have been refused anyway.
        $expiresAt = $claims['exp'] ?? $claims['iat'] + $this->provider->maxTokenAge;

        $cache = $this->cache();

        if ($cache->add($key, $fingerprint, max(1, $expiresAt - $this->clock->now()->getTimestamp() + $this->provider->leeway))) {
            return true;
        }

        if (hash_equals((string) $cache->get($key), $fingerprint)) {
            throw new InvalidToken('This logout token was used before.');
        }

        return false;
    }

    /** A logout token that couldn't be carried out here is taken again when the provider sends it again. */
    public function forgetLogoutToken(string $jti): void
    {
        $this->cache()->forget($this->logoutJtiKey($jti));
    }

    /**
     * A call to the provider's API as this client (client credentials). A
     * token the provider no longer takes is replaced once. Its answer is
     * read at most API_MAX_BYTES as sent, as capped() reads the others'.
     *
     * @param  array<string, mixed>  $data  query for GET, JSON body otherwise
     */
    public function callApi(string $method, string $path, array $data = []): Response
    {
        $send = fn () => $this->capped(self::API_MAX_BYTES)->timeout(10)->withToken($this->clientToken())
            ->send($method, rtrim($this->provider->issuer, '/').$path, [$method === 'GET' ? 'query' : 'json' => $data]);

        $response = $send();

        if ($response->status() === 401) {
            $this->cache()->forget($this->cacheKey('client-token'));
            $response = $send();
        }

        return $response;
    }

    /**
     * A client credentials access token for the provider's API (Lanyard's
     * directory), reused until shortly before it expires. A provider that
     * can't be reached or answers with a 5xx or a redirect is
     * ProviderUnreachable, as on the sign-in paths; a refusal (a 4xx) stays
     * a RequestException.
     */
    public function clientToken(): string
    {
        return $this->cache()->get($this->cacheKey('client-token')) ?? $this->fetchClientToken();
    }

    private function fetchClientToken(): string
    {
        $response = $this->reaching(fn () => self::notRedirected($this->tokenRequest()->post($this->endpoint('token_endpoint'), [
            'grant_type' => 'client_credentials',
            'scope' => self::API_SCOPES,
        ]))->throwIfServerError())->throw();

        $token = $response->json('access_token');

        if (! is_string($token)) {
            throw new RuntimeException('The IdP gave no access token.');
        }

        $this->cache()->put($this->cacheKey('client-token'), $token, max(1, (int) $response->json('expires_in', 60) - 60));

        return $token;
    }

    /**
     * What the provider's introspection endpoint (RFC 7662) says about a
     * token, asked as this client. A provider that can't be reached or
     * answers with a 5xx or a redirect is ProviderUnreachable, and a refusal
     * (a 4xx: this client's credentials, a rate limit) a RequestException:
     * neither says anything about the token. AgentTokens caches the
     * answers.
     *
     * @return array<string, mixed>
     */
    public function introspect(string $token): array
    {
        $response = $this->reaching(fn () => self::notRedirected($this->tokenRequest()->post($this->endpoint('introspection_endpoint'), [
            'token' => $token,
            'token_type_hint' => 'access_token',
        ]))->throwIfServerError())->throw();

        return (array) $response->json();
    }

    /**
     * Check the signature and the times, with the algorithm pinned to RS256
     * and the key taken from the provider's JWKS (RSA signing keys only, so
     * no HMAC-with-the-public-key confusion). No profile loosens this.
     *
     * @param  string|null  $jwksUri  where the keys are published; null: discovery's jwks_uri
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function decode(string $jwt, ?string $jwksUri = null): array
    {
        $segments = explode('.', $jwt);

        if (count($segments) !== 3) {
            throw new InvalidToken('Malformed token.');
        }

        $header = json_decode(JWT::urlsafeB64Decode($segments[0]), true);

        if (! is_array($header) || ($header['alg'] ?? null) !== 'RS256') {
            throw new InvalidToken('Only RS256 tokens are accepted.');
        }

        $kid = $header['kid'] ?? null;

        if ($kid !== null && (! is_string($kid) || $kid === '')) {
            throw new InvalidToken('Malformed key ID.');
        }

        $key = $this->verificationKey($kid, $jwksUri ?? $this->endpoint('jwks_uri'));
        $previousLeeway = JWT::$leeway;
        $previousTimestamp = JWT::$timestamp;
        JWT::$leeway = $this->provider->leeway;
        JWT::$timestamp = $this->clock->now()->getTimestamp();

        try {
            $claims = JWT::decode($jwt, $key);
        } catch (Throwable $exception) {
            throw new InvalidToken('Signature or time check failed: '.$exception->getMessage(), previous: $exception);
        } finally {
            JWT::$leeway = $previousLeeway;
            JWT::$timestamp = $previousTimestamp;
        }

        return [$header, json_decode(json_encode($claims, JSON_THROW_ON_ERROR), true)];
    }

    /** @param  array<string, mixed>  $claims */
    private function assertIssuedForUs(array $claims, bool $requireExpiry = true): void
    {
        if (($claims['iss'] ?? null) !== $this->provider->issuer) {
            throw new InvalidToken('Issued by someone else.');
        }

        $audiences = (array) ($claims['aud'] ?? []);

        if (! in_array($this->provider->clientId, $audiences, true)) {
            throw new InvalidToken('Issued for another client.');
        }

        if (count($audiences) > 1 && ($claims['azp'] ?? null) !== $this->provider->clientId) {
            throw new InvalidToken('Several audiences and we are not the authorized party.');
        }

        if ($requireExpiry && ! is_int($claims['exp'] ?? null)) {
            throw new InvalidToken('No expiry.');
        }

        $issuedAt = $claims['iat'] ?? null;

        if (! is_int($issuedAt)) {
            throw new InvalidToken('No issue time (iat).');
        }

        if ($issuedAt < $this->clock->now()->getTimestamp() - $this->provider->maxTokenAge) {
            throw new InvalidToken('Issued too long ago.');
        }
    }

    /** @param  array<string, mixed>  $claims */
    private function assertSessionId(array $claims, bool $required): void
    {
        $sid = $claims['sid'] ?? null;

        if ($sid === null && ! $required) {
            return;
        }

        if (! is_string($sid) || $sid === '') {
            throw new InvalidToken($sid === null ? 'The IdP gave no session ID.' : 'Malformed session ID.');
        }
    }

    /**
     * The published key a token's kid names. A token without a kid is checked
     * with the one RS256 key the provider publishes, and refused when there
     * are more (OIDC Core 10.1: a kid is required then).
     */
    private function verificationKey(?string $kid, string $jwksUri): Key
    {
        $candidates = $this->candidateKeys($kid, $jwksUri);

        // A new kid may be a key rotation: fetch the keys again, at most once
        // a minute, and keep the ones there are until that succeeds.
        if ($candidates->count() !== 1 && $this->cache()->add($this->jwksCacheKey($jwksUri).'-refreshed', true, 60)) {
            $this->cache()->put($this->jwksCacheKey($jwksUri), $this->published($jwksUri), $this->provider->cacheTtl);
            $candidates = $this->candidateKeys($kid, $jwksUri);
        }

        if ($candidates->count() === 1) {
            return $candidates->sole()['key'];
        }

        throw new InvalidToken($kid === null
            ? 'No key ID, and the IdP publishes more than one key it could be.'
            : 'Signed with a key the IdP does not publish.');
    }

    /** @return Collection<int, array{kid: string|null, key: Key}> */
    private function candidateKeys(?string $kid, string $jwksUri): Collection
    {
        $keys = $this->signingKeys($jwksUri);

        return $kid === null ? $keys : $keys->whereStrict('kid', $kid)->values();
    }

    /**
     * The provider's RSA signing keys for RS256. Keys of other types or for
     * other algorithms are skipped (RFC 7517 5).
     *
     * @return Collection<int, array{kid: string|null, key: Key}>
     */
    private function signingKeys(string $jwksUri): Collection
    {
        $jwks = $this->cache()->remember($this->jwksCacheKey($jwksUri), $this->provider->cacheTtl, fn () => $this->published($jwksUri));

        return collect((array) ($jwks['keys'] ?? []))
            ->filter(fn (mixed $jwk) => is_array($jwk) && ($jwk['kty'] ?? null) === 'RSA' && ($jwk['use'] ?? 'sig') === 'sig' && ($jwk['alg'] ?? 'RS256') === 'RS256')
            ->filter(fn (array $jwk) => is_string($jwk['kid'] ?? null) || ! isset($jwk['kid']))
            ->map(fn (array $jwk) => ['kid' => is_string($jwk['kid'] ?? null) ? $jwk['kid'] : null, 'key' => JWK::parseKey([...$jwk, 'alg' => 'RS256'])])
            ->filter(fn (array $candidate) => $candidate['key'] !== null)
            ->values();
    }

    /**
     * A document the provider publishes (discovery, its keys). One it can't
     * be reached for, or that it answers with an error or a redirect, isn't
     * asked for again for UNREACHABLE_FOR seconds: until then every caller
     * is told at once, so an outage can't hold a worker per request (the
     * back-channel route takes requests from anyone).
     */
    private function published(string $url): mixed
    {
        $unreachable = $this->cacheKey('unreachable');

        if ($this->cache()->has($unreachable)) {
            throw new ProviderUnreachable(self::UNREACHABLE);
        }

        try {
            return $this->reaching(fn () => self::notRedirected($this->capped()->timeout(5)->get($url))->throw()->json());
        } catch (ProviderUnreachable $exception) {
            $this->cache()->put($unreachable, true, self::UNREACHABLE_FOR);

            throw $exception;
        }
    }

    /**
     * A call to the provider: failing to connect, or an error answer it
     * throws for, means the provider can't be reached.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $call
     * @return TResult
     */
    private function reaching(Closure $call): mixed
    {
        try {
            return $call();
        } catch (ConnectionException|RequestException $exception) {
            $this->log->warning('The identity provider can\'t be reached.', ['provider' => $this->provider->name, 'reason' => $exception->getMessage()]);

            throw new ProviderUnreachable(self::UNREACHABLE, previous: $exception);
        }
    }

    /** A request to the token endpoint, the client authenticated with HTTP Basic (RFC 6749 2.3.1). */
    private function tokenRequest(): PendingRequest
    {
        return $this->capped()->asForm()->timeout(10)
            ->withBasicAuth(urlencode($this->provider->clientId), urlencode($this->provider->clientSecret));
    }

    /**
     * Every call to the provider: redirects never followed, so none reaches
     * a host it didn't name. A 3xx comes back as the answer: the sign-in
     * calls refuse it as they refuse any answer but a 2xx, and every other
     * call through notRedirected(), as the provider being unreachable.
     */
    private function http(): PendingRequest
    {
        return $this->http->acceptJson()->withoutRedirecting()
            ->when($this->provider->caBundle, fn (PendingRequest $http, string $ca) => $http->withOptions(['verify' => $ca]));
    }

    /**
     * A call to the provider whose answer is read at most $maxBytes, as
     * core's MetadataDocuments and SenderKeys read theirs: curl stops once
     * the answer announces or reaches more (CappedAnswer), so it's a failed
     * connection and the provider can't be reached. Counted as sent and
     * never inflated, so a small compressed answer can't grow past it: asked
     * for as it is (identity), and one compressed anyway isn't JSON as sent,
     * so it's refused. One request per call: the cap holds that answer.
     */
    private function capped(int $maxBytes = self::MAX_BYTES): PendingRequest
    {
        $cap = new CappedAnswer($maxBytes, function () use ($maxBytes): void {
            $this->log->warning("The identity provider's answer is over {$maxBytes} bytes, so it isn't read.", ['provider' => $this->provider->name]);
        });

        return $this->http()
            ->withHeaders(['Accept-Encoding' => 'identity'])
            ->withOptions($cap->options());
    }

    /**
     * The answer, unless it's a redirect, which is thrown as an error answer
     * (a RequestException, so reaching() makes the provider unreachable):
     * its body is never read as the document or answer asked for.
     */
    private static function notRedirected(Response $response): Response
    {
        return $response->redirect() ? throw new RequestException($response) : $response;
    }

    /** The app's default cache store, as it is configured now. */
    private function cache(): Cache
    {
        return $this->caches->store();
    }

    private function logoutJtiKey(string $jti): string
    {
        return $this->cacheKey('logout-jti.'.hash('sha256', $jti));
    }

    /** Per key set, so discovery's and the SSF configuration's share one when they name the same URL. */
    private function jwksCacheKey(string $jwksUri): string
    {
        return $this->cacheKey('jwks.'.hash('xxh128', $jwksUri));
    }

    private function cacheKey(string $name): string
    {
        return 'oidc.'.hash('xxh128', $this->provider->issuer.'|'.$this->provider->clientId).'.'.$name;
    }

    public static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
