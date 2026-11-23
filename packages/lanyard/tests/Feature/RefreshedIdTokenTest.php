<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Signing\Tokens;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refresh with openid among the scopes it grants returns a new ID token
 * for the sign in its chain began with: the same sub, sid, auth_time, acr,
 * amr, azp and ID-token claims request, and no nonce (OIDC Core 12.2).
 */
final class RefreshedIdTokenTest extends TestCase
{
    use SignsIn;

    private const array SIGN_IN = ['iss', 'aud', 'sub', 'sid', 'auth_time', 'acr', 'amr', 'azp'];

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        $this->client = $this->registerApp('app');
        app(Clients::class)->setRefreshTokens($this->client, true);
        $this->host()->signIn(User::fixture('Ada'), 'high', ['pwd', 'otp']);
    }

    public function test_a_refresh_returns_the_chains_sign_in_again_without_its_nonce(): void
    {
        $signedIn = $this->redeem($this->client, $this->code())->assertOk()->json();
        $first = $this->claimsOf($signedIn['id_token']);
        $this->travel(5)->minutes();

        $refreshed = $this->refresh($signedIn['refresh_token'])->assertOk()->json();
        $claims = $this->claimsOf($refreshed['id_token']);
        $again = $this->claimsOf($this->refresh($refreshed['refresh_token'])->assertOk()->json('id_token'));

        $this->assertSame(['high', ['pwd', 'otp'], 'the-nonce'], [$first['acr'], $first['amr'], $first['nonce']]);
        $this->assertSame(array_intersect_key($first, array_flip(self::SIGN_IN)), array_intersect_key($claims, array_flip(self::SIGN_IN)));
        $this->assertSame(array_intersect_key($first, array_flip(self::SIGN_IN)), array_intersect_key($again, array_flip(self::SIGN_IN)));
        $this->assertSame([$first['email'], $first['email']], [$claims['email'], $again['email']], 'The ID-token claims request is asked again.');
        $this->assertArrayNotHasKey('nonce', $claims);
        $this->assertArrayNotHasKey('nonce', $again);
        $this->assertSame(now()->getTimestamp(), $claims['iat']->getTimestamp(), 'Issued now, for the sign in five minutes ago.');
    }

    public function test_a_refresh_narrowed_to_leave_out_openid_gets_no_id_token(): void
    {
        $refreshToken = $this->redeem($this->client, $this->code())->assertOk()->json('refresh_token');

        $withoutOpenid = $this->refresh($refreshToken, ['scope' => 'email'])->assertOk()->json();
        $this->assertArrayNotHasKey('id_token', $withoutOpenid);

        $this->claimsOf($this->refresh($withoutOpenid['refresh_token'], ['scope' => 'openid'])->assertOk()->json('id_token'));
    }

    private function code(): string
    {
        $location = (string) $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $this->client->id,
            'redirect_uri' => $this->client->redirect_uris[0],
            'scope' => 'openid email',
            'state' => 'the-state',
            'nonce' => 'the-nonce',
            'claims' => json_encode(['id_token' => ['email' => null]]),
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
        ]))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $code = $query['code'] ?? '';

        return is_string($code) ? $code : '';
    }

    /**
     * @param  array<string, string>  $parameters
     * @return TestResponse<Response>
     */
    private function refresh(string $refreshToken, array $parameters = []): TestResponse
    {
        return $this->post(route('lanyard.token'), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $this->client->id,
            'client_secret' => $this->secretOf('app'),
            ...$parameters,
        ]);
    }

    /** @return array<string, mixed> the claims of an ID token the IdP signed */
    private function claimsOf(mixed $idToken): array
    {
        $this->assertIsString($idToken);
        $claims = app(Tokens::class)->readHint($idToken);
        $this->assertNotNull($claims, 'Signed by the IdP.');

        return $claims;
    }
}
