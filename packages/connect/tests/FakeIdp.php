<?php

namespace Lanyard\Connect\Tests;

use Closure;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Lanyard\Connect\Http\Controllers\SecurityEventController;
use Lanyard\Connect\OidcClient;
use RuntimeException;
use stdClass;

/**
 * An OpenID provider for tests: its own RSA key, a discovery document and
 * JWKS served through Http::fake(), and tokens signed however a test needs.
 * It configures itself as a provider of lanyard-connect.
 */
class FakeIdp
{
    public const string CLIENT_ID = 'client-a';

    public const string KID = 'test-key';

    public string $privateKey;

    /** @var array<string, mixed> */
    public array $jwk;

    /** @var array<string, mixed>|null what the token endpoint answers next */
    public ?array $tokenResponse = null;

    /** @var list<array<string, mixed>> */
    public array $tokenRequests = [];

    /** @var list<string> the Authorization header of each token request */
    public array $tokenAuthorizations = [];

    /** @var array<string, mixed> discovery's metadata beyond the issuer and the endpoints */
    public array $metadata = ['authorization_response_iss_parameter_supported' => true];

    /** @var array<string, mixed> what userinfo answers, beyond sub */
    public array $userinfo = ['email' => 'alice@example.com', 'name' => 'Alice'];

    public int $userinfoStatus = 200;

    /** @var array<string, mixed>|null merged over the SSF configuration's issuer and jwks_uri; null: it has none (404) */
    public ?array $ssfConfiguration = [];

    public string $sub = 'pairwise-sub-1';

    /** What every call gets instead while the provider is down; null while it's up. */
    private ?Closure $outage = null;

    /**
     * Each issuer's key pair, made once per test process: an RSA key takes
     * tens of milliseconds to make. Per issuer, so two providers in one test
     * still sign with different keys.
     *
     * @var array<string, array{0: string, 1: array<string, mixed>}>
     */
    private static array $keyPairs = [];

    /** @param  array<string, mixed>  $config  merged over the provider's config */
    public function __construct(
        public readonly string $provider = 'default',
        public readonly string $issuer = 'https://idp.example',
        array $config = [],
    ) {
        [$this->privateKey, $this->jwk] = self::$keyPairs[$issuer] ??= self::keyPair(self::KID);

        config(["lanyard-connect.providers.{$provider}" => [
            'profile' => 'standard',
            'issuer' => $issuer,
            'client_id' => self::CLIENT_ID,
            'client_secret' => 'secret-a',
            ...$config,
        ]]);

        Http::fake(fn (Request $request) => $this->outage !== null && str_starts_with($request->url(), $issuer) ? ($this->outage)($request) : match ($request->url()) {
            "{$issuer}/.well-known/openid-configuration" => Http::response([
                'issuer' => $issuer,
                'authorization_endpoint' => "{$issuer}/authorize",
                'token_endpoint' => "{$issuer}/token",
                'userinfo_endpoint' => "{$issuer}/userinfo",
                'jwks_uri' => "{$issuer}/jwks",
                ...$this->metadata,
            ]),
            "{$issuer}/jwks" => Http::response(['keys' => [$this->jwk]]),
            // SSF 7.2: the well-known segment goes before the issuer's path.
            preg_replace('#^(https?://[^/]+)#', '$1/.well-known/ssf-configuration', $issuer) => $this->ssfConfiguration === null
                ? Http::response(['error' => 'not_found'], 404)
                : Http::response(['spec_version' => '1_0', 'issuer' => $issuer, 'jwks_uri' => "{$issuer}/jwks", ...$this->ssfConfiguration]),
            "{$issuer}/token" => $this->token($request),
            "{$issuer}/userinfo" => $this->userinfoStatus === 200
                ? Http::response(['sub' => $this->sub, ...$this->userinfo])
                : Http::response(['error' => 'slow_down'], $this->userinfoStatus),
            default => null,
        });
    }

    public function becomeUnreachable(): void
    {
        $this->outage = Http::failedConnection();
    }

    public function answerEverythingWith(int $status): void
    {
        $this->outage = fn () => Http::response(['error' => 'unavailable'], $status);
    }

    public function comeBack(): void
    {
        $this->outage = null;
    }

    /** @return array{0: string, 1: array<string, mixed>} private key PEM, public JWK */
    public static function keyPair(string $kid): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]) ?: throw new RuntimeException('OpenSSL made no key.');
        openssl_pkey_export($key, $pem);
        $rsa = (openssl_pkey_get_details($key) ?: throw new RuntimeException('OpenSSL describes no key.'))['rsa'];

        return [$pem, [
            'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $kid,
            'n' => OidcClient::base64url($rsa['n']), 'e' => OidcClient::base64url($rsa['e']),
        ]];
    }

    private function token(Request $request): mixed
    {
        $this->tokenRequests[] = $request->data();
        $this->tokenAuthorizations[] = $request->header('Authorization')[0] ?? '';

        if (($request->data()['grant_type'] ?? null) === 'client_credentials') {
            return Http::response(['token_type' => 'Bearer', 'access_token' => 'client-token-'.count($this->tokenRequests), 'expires_in' => 3600]);
        }

        return Http::response($this->tokenResponse ?? ['error' => 'invalid_grant'], $this->tokenResponse ? 200 : 400);
    }

    /**
     * @param  array<string, mixed>  $claims  merged over valid ID token claims; null removes one
     * @param  array<string, mixed>  $header  merged over typ JWT and the kid; null removes one
     */
    public function idToken(array $claims = [], array $header = []): string
    {
        return $this->sign([
            'iss' => $this->issuer,
            'sub' => $this->sub,
            'aud' => self::CLIENT_ID,
            'iat' => time(),
            'exp' => time() + 300,
            'auth_time' => time() - 10,
            'nonce' => 'the-nonce',
            'sid' => 'idp-session-1',
            'acr' => 'aal2',
            ...$claims,
        ], $header);
    }

    /**
     * @param  array<string, mixed>  $claims  merged over valid logout token claims; null removes one
     * @param  array<string, mixed>  $header  merged over typ logout+jwt; null removes one
     */
    public function logoutToken(array $claims = [], array $header = []): string
    {
        return $this->sign([
            'iss' => $this->issuer,
            'aud' => self::CLIENT_ID,
            'iat' => time(),
            'exp' => time() + 120,
            'jti' => (string) Str::uuid(),
            'sid' => 'idp-session-1',
            'sub' => $this->sub,
            'events' => [OidcClient::BACKCHANNEL_LOGOUT_EVENT => new stdClass],
            ...$claims,
        ], ['typ' => 'logout+jwt', ...$header]);
    }

    /**
     * A CAEP session-revoked SET, as a Lanyard IdP pushes it: the person
     * and their provider session in a complex subject.
     *
     * @param  array<string, mixed>  $claims  merged over valid SET claims; null removes one
     * @param  array<string, mixed>  $header  merged over typ secevent+jwt; null removes one
     */
    public function securityEvent(array $claims = [], array $header = []): string
    {
        return $this->sign([
            'iss' => $this->issuer,
            'aud' => self::CLIENT_ID,
            'iat' => time(),
            'jti' => (string) Str::uuid(),
            'txn' => (string) Str::uuid(),
            'sub_id' => [
                'format' => 'complex',
                'user' => ['format' => 'iss_sub', 'iss' => $this->issuer, 'sub' => $this->sub],
                'session' => ['format' => 'opaque', 'id' => 'idp-session-1'],
            ],
            'events' => [SecurityEventController::SESSION_REVOKED => ['event_timestamp' => time(), 'reason_admin' => ['en' => 'The session ended at the identity provider.']]],
            ...$claims,
        ], ['typ' => 'secevent+jwt', ...$header]);
    }

    /**
     * Signed with RS256, built by hand so a test can leave typ out.
     *
     * @param  array<string, mixed>  $claims  null removes one
     * @param  array<string, mixed>  $header  merged over typ JWT and the kid; null removes one
     */
    public function sign(array $claims, array $header = []): string
    {
        $withoutNulls = fn (array $values) => array_filter($values, fn ($value) => $value !== null);
        $encode = fn (array $part) => JWT::urlsafeB64Encode((string) json_encode($withoutNulls($part), JSON_UNESCAPED_SLASHES));

        $signed = $encode(['typ' => 'JWT', 'alg' => 'RS256', 'kid' => self::KID, ...$header]).'.'.$encode($claims);
        openssl_sign($signed, $signature, $this->privateKey, OPENSSL_ALGO_SHA256);

        return $signed.'.'.JWT::urlsafeB64Encode($signature);
    }

    /** The same claims, unsigned (alg none) or signed with HS256 under the public key. */
    public function forged(string $algorithm, string $token): string
    {
        [$header, $payload] = explode('.', $token);
        $header = [...json_decode(JWT::urlsafeB64Decode($header), true), 'alg' => $algorithm];
        $claims = json_decode(JWT::urlsafeB64Decode($payload), true);

        if ($algorithm === 'none') {
            return JWT::urlsafeB64Encode((string) json_encode($header)).'.'.$payload.'.';
        }

        $private = openssl_pkey_get_private($this->privateKey) ?: throw new RuntimeException('OpenSSL reads no key.');
        $public = (openssl_pkey_get_details($private) ?: throw new RuntimeException('OpenSSL describes no key.'))['key'];

        return JWT::encode($claims, $public, $algorithm, head: $header);
    }
}
