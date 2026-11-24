<?php

namespace Tests;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Lanyard\Connect\OidcClient;

/**
 * An identity provider for tests: its own RSA key, a discovery document and
 * JWKS served through Http::fake(), and tokens signed however a test needs.
 */
class FakeIdp
{
    public const string ISSUER = 'https://idp.example';

    public const string CLIENT_ID = 'client-a';

    public const string KID = 'test-key';

    public string $privateKey;

    /** @var array<string, mixed> */
    public array $jwk;

    /** @var array<string, mixed>|null what the token endpoint answers next */
    public ?array $tokenResponse = null;

    /** @var array<int, array<string, mixed>> */
    public array $tokenRequests = [];

    /** @var list<string> the Authorization header of each token request */
    public array $tokenAuthorizations = [];

    /** @var list<array<string, mixed>> published in the JWKS after the signing key */
    public array $otherKeys = [];

    /** Whether discovery says authorization responses carry iss (RFC 9207 3). */
    public bool $advertisesIss = true;

    /** @var array<string, mixed> what userinfo answers */
    public array $userinfo = ['sub' => 'pairwise-sub-1', 'email' => 'alice@example.com', 'email_verified' => true, 'name' => 'Alice'];

    public int $userinfoStatus = 200;

    /** @var list<string> the access tokens userinfo was asked with */
    public array $userinfoTokens = [];

    /**
     * The signing key pair, made once per test process: an RSA key takes
     * tens of milliseconds to make.
     *
     * @var array{0: string, 1: array<string, mixed>}|null
     */
    private static ?array $keyPair = null;

    public function __construct()
    {
        [$this->privateKey, $this->jwk] = self::$keyPair ??= self::keyPair(self::KID);

        config([
            'lanyard-connect.providers.default.issuer' => self::ISSUER,
            'lanyard-connect.providers.default.client_id' => self::CLIENT_ID,
            'lanyard-connect.providers.default.client_secret' => 'secret-a',
        ]);

        Http::fake(function ($request) {
            return match (true) {
                $request->url() === self::ISSUER.'/.well-known/openid-configuration' => Http::response([
                    'issuer' => self::ISSUER,
                    'authorization_endpoint' => self::ISSUER.'/oauth/authorize',
                    'token_endpoint' => self::ISSUER.'/oauth/token',
                    'userinfo_endpoint' => self::ISSUER.'/oauth/userinfo',
                    'jwks_uri' => self::ISSUER.'/oauth/jwks',
                    'end_session_endpoint' => self::ISSUER.'/oauth/logout',
                    'authorization_response_iss_parameter_supported' => $this->advertisesIss,
                ]),
                $request->url() === self::ISSUER.'/oauth/jwks' => Http::response(['keys' => [$this->jwk, ...$this->otherKeys]]),
                $request->url() === self::ISSUER.'/oauth/token' => $this->token($request->data(), $request->header('Authorization')[0] ?? ''),
                $request->url() === self::ISSUER.'/oauth/userinfo' => $this->answerUserinfo($request->header('Authorization')[0] ?? ''),
                default => null,
            };
        });
    }

    /** @return array{0: string, 1: array<string, mixed>} private key PEM, public JWK */
    public static function keyPair(string $kid): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $rsa = openssl_pkey_get_details($key)['rsa'];

        return [$pem, [
            'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $kid,
            'n' => OidcClient::base64url($rsa['n']), 'e' => OidcClient::base64url($rsa['e']),
        ]];
    }

    /** @param  array<string, mixed>  $data */
    private function token(array $data, string $authorization): mixed
    {
        $this->tokenRequests[] = $data;
        $this->tokenAuthorizations[] = $authorization;

        if (($data['grant_type'] ?? null) === 'client_credentials') {
            return Http::response(['token_type' => 'Bearer', 'access_token' => 'client-token-'.count($this->tokenRequests), 'expires_in' => 3600]);
        }

        return Http::response($this->tokenResponse ?? ['error' => 'invalid_grant'], $this->tokenResponse ? 200 : 400);
    }

    private function answerUserinfo(string $authorization): mixed
    {
        $this->userinfoTokens[] = str_replace('Bearer ', '', $authorization);

        return Http::response($this->userinfoStatus === 200 ? $this->userinfo : ['error' => 'invalid_token'], $this->userinfoStatus);
    }

    /**
     * @param  array<string, mixed>  $claims  merged over valid ID token claims; null removes one
     * @param  array<string, mixed>  $header
     */
    public function idToken(array $claims = [], ?string $key = null, array $header = []): string
    {
        return $this->sign([
            'iss' => self::ISSUER,
            'sub' => 'pairwise-sub-1',
            'aud' => self::CLIENT_ID,
            'iat' => time(),
            'exp' => time() + 300,
            'auth_time' => time() - 10,
            'nonce' => 'the-nonce',
            'sid' => 'idp-session-1',
            'acr' => 'aal2',
            'amr' => ['pwd', 'otp', 'mfa'],
            ...$claims,
        ], $key, $header);
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $header
     */
    public function logoutToken(array $claims = [], array $header = []): string
    {
        return $this->sign([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'iat' => time(),
            'exp' => time() + 120,
            'jti' => (string) Str::uuid(),
            'sid' => 'idp-session-1',
            'sub' => 'pairwise-sub-1',
            'events' => [OidcClient::BACKCHANNEL_LOGOUT_EVENT => new \stdClass],
            ...$claims,
        ], null, ['typ' => 'logout+jwt', ...$header]);
    }

    /**
     * @param  array<string, mixed>  $claims  null removes one
     * @param  array<string, mixed>  $header  merged over the kid; null removes one
     */
    public function sign(array $claims, ?string $key = null, array $header = []): string
    {
        $withoutNulls = fn (array $values) => array_filter($values, fn ($value) => $value !== null);

        return JWT::encode($withoutNulls($claims), $key ?? $this->privateKey, 'RS256', head: $withoutNulls(['kid' => self::KID, ...$header]));
    }
}
