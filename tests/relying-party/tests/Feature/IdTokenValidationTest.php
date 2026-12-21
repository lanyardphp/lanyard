<?php

use Firebase\JWT\JWT;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Lanyard\Connect\InvalidToken;
use Lanyard\Connect\OidcClient;
use Tests\FakeIdp;

beforeEach(function () {
    $this->idp = new FakeIdp;
    $this->oidc = app(OidcClient::class);
});

it('accepts a valid ID token', function () {
    $claims = $this->oidc->validateIdToken($this->idp->idToken(), 'the-nonce');

    expect($claims)->toMatchArray(['sub' => 'pairwise-sub-1', 'sid' => 'idp-session-1', 'acr' => 'aal2']);
});

it('refuses an ID token', function (Closure $token, string $reason) {
    expect(fn () => $this->oidc->validateIdToken($token($this->idp), 'the-nonce', 300))
        ->toThrow(InvalidToken::class, $reason);
})->with([
    'with a bad signature' => [fn (FakeIdp $idp) => $idp->idToken(key: FakeIdp::keyPair(FakeIdp::KID)[0]), 'Signature'],
    'with a tampered payload' => [function (FakeIdp $idp) {
        [$header, , $signature] = explode('.', $idp->idToken());
        $payload = JWT::urlsafeB64Encode(json_encode(['iss' => FakeIdp::ISSUER, 'aud' => FakeIdp::CLIENT_ID, 'sub' => 'someone-else', 'nonce' => 'the-nonce', 'iat' => time(), 'exp' => time() + 60]));

        return "{$header}.{$payload}.{$signature}";
    }, 'Signature'],
    'for another client' => [fn (FakeIdp $idp) => $idp->idToken(['aud' => 'client-b']), 'another client'],
    'for several audiences without azp' => [fn (FakeIdp $idp) => $idp->idToken(['aud' => [FakeIdp::CLIENT_ID, 'client-b']]), 'authorized party'],
    'from another issuer' => [fn (FakeIdp $idp) => $idp->idToken(['iss' => 'https://evil.example']), 'someone else'],
    'with the wrong nonce' => [fn (FakeIdp $idp) => $idp->idToken(['nonce' => 'other-nonce']), 'nonce'],
    'without a nonce' => [fn (FakeIdp $idp) => $idp->idToken(['nonce' => null]), 'nonce'],
    'that expired' => [fn (FakeIdp $idp) => $idp->idToken(['exp' => time() - 120]), 'Expired'],
    'without exp' => [fn (FakeIdp $idp) => $idp->idToken(['exp' => null]), 'No expiry'],
    'issued too long ago' => [fn (FakeIdp $idp) => $idp->idToken(['iat' => time() - 3600, 'exp' => time() + 60]), 'too long ago'],
    'without iat' => [fn (FakeIdp $idp) => $idp->idToken(['iat' => null]), 'No issue time'],
    'issued in the future' => [fn (FakeIdp $idp) => $idp->idToken(['iat' => time() + 600]), 'Signature or time'],
    'without a subject' => [fn (FakeIdp $idp) => $idp->idToken(['sub' => null]), 'No subject'],
    'verified longer ago than max_age' => [fn (FakeIdp $idp) => $idp->idToken(['auth_time' => time() - 600]), 'last 300 seconds'],
    'without auth_time when max_age was asked' => [fn (FakeIdp $idp) => $idp->idToken(['auth_time' => null]), 'last 300 seconds'],
    'signed with a key the IdP does not publish' => [fn (FakeIdp $idp) => $idp->idToken(header: ['kid' => 'unknown']), 'does not publish'],
    'signed with HS256 using the public key' => [function (FakeIdp $idp) {
        $public = openssl_pkey_get_details(openssl_pkey_get_private($idp->privateKey))['key'];

        return JWT::encode(['iss' => FakeIdp::ISSUER, 'aud' => FakeIdp::CLIENT_ID, 'sub' => 'x', 'nonce' => 'the-nonce', 'iat' => time(), 'exp' => time() + 60], $public, 'HS256', FakeIdp::KID);
    }, 'Only RS256'],
    'with alg none' => [function () {
        $segment = fn (array $data) => JWT::urlsafeB64Encode(json_encode($data));

        return $segment(['alg' => 'none', 'kid' => FakeIdp::KID]).'.'.$segment(['iss' => FakeIdp::ISSUER, 'aud' => FakeIdp::CLIENT_ID, 'sub' => 'x', 'nonce' => 'the-nonce', 'iat' => time(), 'exp' => time() + 60]).'.';
    }, 'Only RS256'],
    'that is a logout token' => [fn (FakeIdp $idp) => $idp->idToken(header: ['typ' => 'logout+jwt']), 'Not an ID token'],
    'that is not a JWT' => [fn () => 'not-a-token', 'Malformed'],
]);

it('picks up a rotated key by fetching the JWKS again', function () {
    $this->oidc->validateIdToken($this->idp->idToken(), 'the-nonce');

    [$newKey, $newJwk] = FakeIdp::keyPair('rotated');
    $this->idp->jwk = $newJwk;

    $claims = $this->oidc->validateIdToken($this->idp->idToken(key: $newKey, header: ['kid' => 'rotated']), 'the-nonce');

    expect($claims['sub'])->toBe('pairwise-sub-1');
});

it('checks an ID token without a kid against the one RS256 key the IdP publishes, whatever else it publishes', function () {
    $this->idp->jwk = Arr::except($this->idp->jwk, ['kid', 'alg']);
    $this->idp->otherKeys = [
        ['kty' => 'EC', 'crv' => 'P-256', 'use' => 'sig', 'x' => 'MKBCTNIcKUSDii11ySs3526iDZ8AiTo7Tu6KPAqv7D4', 'y' => '4Etl6SRW2YiLUrN5vfvVHuhp7x8PxltmWWlbbM4IFyM'],
        [...FakeIdp::keyPair('encryption')[1], 'use' => 'enc', 'alg' => 'RSA-OAEP'],
    ];

    $claims = $this->oidc->validateIdToken($this->idp->idToken(header: ['kid' => null]), 'the-nonce');

    expect($claims['sub'])->toBe('pairwise-sub-1');
});

it('refuses an ID token without a kid when the IdP publishes more than one RS256 key (OIDC Core 10.1)', function () {
    $this->idp->otherKeys = [FakeIdp::keyPair('second')[1]];

    expect(fn () => $this->oidc->validateIdToken($this->idp->idToken(header: ['kid' => null]), 'the-nonce'))
        ->toThrow(InvalidToken::class, 'No key ID');
});

it('only trusts a discovery document that names the configured issuer', function () {
    config(['lanyard-connect.providers.default.issuer' => 'https://other.example']);

    Http::fake(['https://other.example/*' => Http::response(['issuer' => 'https://evil.example'])]);

    expect(fn () => app(OidcClient::class)->discovery())->toThrow(RuntimeException::class, 'different issuer');
});
