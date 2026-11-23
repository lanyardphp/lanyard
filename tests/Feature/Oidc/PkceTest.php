<?php

namespace Tests\Feature\Oidc;

/**
 * PKCE with S256 for every client, except a confidential one registered
 * with --pkce-optional, which may leave it out (but still never send plain).
 */
class PkceTest extends OidcTestCase
{
    private const array WITHOUT_PKCE = ['code_challenge' => null, 'code_challenge_method' => null];

    public function test_pkce_with_s256_is_required()
    {
        $this->signedIn();

        $this->assertSame('invalid_request', $this->redirectQuery($this->get($this->authorizeUrl(['code_challenge_method' => 'plain'])))['error']);
        $this->assertSame('invalid_request', $this->redirectQuery($this->get($this->authorizeUrl(['code_challenge_method' => null])))['error']);
        $this->assertSame('invalid_request', $this->redirectQuery($this->get($this->authorizeUrl(self::WITHOUT_PKCE)))['error']);
    }

    public function test_a_confidential_client_with_pkce_optional_completes_the_code_flow_without_it()
    {
        $client = $this->makeClient('Conformance', 'https://suite.test', pkceOptional: true);
        $code = $this->signedIn()->codeFor($client, self::WITHOUT_PKCE);

        $idToken = $this->exchange($code, $client, ['code_verifier' => null])->assertOk()->json('id_token');

        $this->assertSame($client->id, $this->verify($idToken)['aud']);
    }

    public function test_pkce_optional_still_refuses_the_plain_method()
    {
        $client = $this->makeClient('Conformance', 'https://suite.test', pkceOptional: true);
        $response = $this->signedIn()->get($this->authorizeUrl(['code_challenge_method' => 'plain'], $client));

        $this->assertSame('invalid_request', $this->redirectQuery($response, $client)['error']);
    }

    public function test_a_public_client_cannot_be_let_off_pkce()
    {
        $client = $this->makeClient('Public', 'https://public.test', pkceOptional: true);
        $client->forceFill(['secret' => null])->save();

        $this->assertTrue($client->refresh()->requiresPkce());

        $this->signedIn()->get($this->authorizeUrl(self::WITHOUT_PKCE, $client))
            ->assertStatus(400)
            ->assertJson(['error' => 'invalid_request']);
    }
}
