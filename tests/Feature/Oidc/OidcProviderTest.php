<?php

namespace Tests\Feature\Oidc;

use Illuminate\Support\Facades\DB;
use Lanyard\Signing\Tokens;
use RuntimeException;

class OidcProviderTest extends OidcTestCase
{
    public function test_the_discovery_document_describes_the_provider()
    {
        $this->getJson('/.well-known/openid-configuration')
            ->assertOk()
            ->assertJson([
                'issuer' => 'https://idp.example',
                'authorization_endpoint' => 'https://idp.example/oauth/authorize',
                'token_endpoint' => 'https://idp.example/oauth/token',
                'userinfo_endpoint' => 'https://idp.example/oauth/userinfo',
                'jwks_uri' => 'https://idp.example/oauth/jwks',
                'end_session_endpoint' => 'https://idp.example/oauth/logout',
                'response_types_supported' => ['code'],
                'subject_types_supported' => ['pairwise'],
                'id_token_signing_alg_values_supported' => ['RS256'],
                'code_challenge_methods_supported' => ['S256'],
                'acr_values_supported' => ['aal1', 'aal2', 'aal3'],
                'backchannel_logout_supported' => true,
                'backchannel_logout_session_supported' => true,
            ]);
    }

    public function test_outside_local_and_testing_the_issuer_has_to_be_https()
    {
        config(['lanyard.issuer' => 'http://idp.example']);

        $this->app->detectEnvironment(fn () => 'local');
        $this->assertSame('http://idp.example', app(Tokens::class)->issuer());

        $this->app->detectEnvironment(fn () => 'production');
        $this->assertThrows(fn () => app(Tokens::class)->issuer(), RuntimeException::class, 'LANYARD_ISSUER');
        $this->getJson('/.well-known/openid-configuration')->assertServerError();

        config(['lanyard.issuer' => 'https://idp.example']);
        $this->assertSame('https://idp.example', app(Tokens::class)->issuer());
    }

    public function test_the_jwks_publishes_the_signing_key_with_a_kid()
    {
        $key = $this->getJson('/oauth/jwks')->assertOk()->json('keys.0');

        $this->assertSame(['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256'], array_intersect_key($key, array_flip(['kty', 'use', 'alg'])));
        $this->assertNotEmpty($key['kid']);
        $this->assertArrayNotHasKey('d', $key);
    }

    public function test_the_code_flow_issues_an_id_token_that_verifies_against_the_jwks()
    {
        $response = $this->signedIn()->exchange($this->codeFor())->assertOk();

        $header = json_decode(base64_decode(strtr(explode('.', $response->json('id_token'))[0], '-_', '+/')), true);
        $claims = $this->verify($response->json('id_token'));

        $this->assertSame('RS256', $header['alg']);
        $this->assertSame($this->getJson('/oauth/jwks')->json('keys.0.kid'), $header['kid']);
        $this->assertSame('https://idp.example', $claims['iss']);
        $this->assertSame($this->client->id, $claims['aud']);
        $this->assertSame($this->storedSubject($this->client), $claims['sub']);
        $this->assertNotSame((string) $this->user->id, $claims['sub']);
        $this->assertSame('the-nonce', $claims['nonce']);
        $this->assertSame('aal2', $claims['acr']);
        $this->assertEqualsCanonicalizing(['pwd', 'otp', 'mfa'], $claims['amr']);
        $this->assertEqualsWithDelta(time(), $claims['auth_time'], 5);
        $this->assertSame(300, $claims['exp'] - $claims['iat']);
        $this->assertNotEmpty($claims['sid']);
        $this->assertNotEmpty($claims['jti']);

        // The claims the scopes ask for come from userinfo (OIDC Core 5.4).
        foreach (['email', 'email_verified', 'name'] as $claim) {
            $this->assertArrayNotHasKey($claim, $claims);
        }

        $userinfo = $this->userinfo($response->json('access_token'))->json();
        $this->assertSame('alice@example.test', $userinfo['email']);
        $this->assertTrue($userinfo['email_verified']);
        $this->assertSame('Alice Example', $userinfo['name']);
    }

    public function test_claims_follow_the_scopes()
    {
        $tokens = $this->signedIn()->exchange($this->codeFor(overrides: ['scope' => 'openid']))->json();
        $claims = $this->verify($tokens['id_token']);

        $this->assertArrayNotHasKey('email', $claims);
        $this->assertArrayNotHasKey('name', $claims);
        $this->userinfo($tokens['access_token'])->assertExactJson(['sub' => $this->storedSubject($this->client)]);
    }

    public function test_the_nonce_round_trips_and_is_optional()
    {
        $this->signedIn();
        $this->assertSame('another-nonce', $this->verify($this->exchange($this->codeFor(overrides: ['nonce' => 'another-nonce']))->json('id_token'))['nonce']);
        $this->assertArrayNotHasKey('nonce', $this->verify($this->exchange($this->codeFor(overrides: ['nonce' => null]))->json('id_token')));
    }

    public function test_subjects_are_pairwise_per_client_and_recorded_as_grants()
    {
        $other = $this->makeClient('App B', 'http://b.test');

        $this->signedIn();
        $subA = $this->verify($this->exchange($this->codeFor())->json('id_token'))['sub'];
        $subB = $this->verify($this->exchange($this->codeFor($other), $other)->json('id_token'))['sub'];

        $this->assertNotSame($subA, $subB);
        $this->assertEqualsCanonicalizing([
            [$this->client->id, $subA],
            [$other->id, $subB],
        ], DB::table('lanyard_grants')->where('user_id', $this->user->id)->get()->map(fn ($grant) => [$grant->client_id, $grant->sub])->all());
    }

    public function test_the_sid_stays_the_same_within_a_session_and_differs_per_client()
    {
        $other = $this->makeClient('App B', 'http://b.test');

        $this->signedIn();
        $first = $this->verify($this->exchange($this->codeFor())->json('id_token'))['sid'];
        $again = $this->verify($this->exchange($this->codeFor())->json('id_token'))['sid'];
        $forB = $this->verify($this->exchange($this->codeFor($other), $other)->json('id_token'))['sid'];

        $this->assertSame($first, $again);
        $this->assertNotSame($first, $forB);
    }

    public function test_the_access_token_is_opaque_and_answers_userinfo_with_the_pairwise_sub()
    {
        $tokens = $this->signedIn()->exchange($this->codeFor())->json();

        $this->assertCount(2, explode('.', $tokens['access_token']), 'Not a JWT');

        $this->app['auth']->forgetGuards();
        $this->withToken($tokens['access_token'])->getJson('/oauth/userinfo')
            ->assertOk()
            ->assertExactJson([
                'sub' => $this->storedSubject($this->client),
                'email' => 'alice@example.test',
                'email_verified' => true,
                'name' => 'Alice Example',
                'updated_at' => $this->user->fresh()?->updated_at?->getTimestamp(),
            ]);
    }

    public function test_userinfo_refuses_an_id_token_and_a_forged_token()
    {
        $tokens = $this->signedIn()->exchange($this->codeFor())->json();
        [$id] = explode('.', $tokens['access_token']);

        foreach ([$tokens['id_token'], $id.'.forged', $id] as $bearer) {
            $this->app['auth']->forgetGuards();
            $this->withToken($bearer)->getJson('/oauth/userinfo')->assertUnauthorized();
        }
    }

    public function test_a_code_works_once()
    {
        $code = $this->signedIn()->codeFor();

        $this->exchange($code)->assertOk();
        $this->exchange($code)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
    }

    public function test_the_code_needs_the_right_verifier_and_secret()
    {
        $this->signedIn();

        $this->exchange($this->codeFor(), overrides: ['code_verifier' => str_repeat('x', 64)])->assertStatus(400);
        $this->exchange($this->codeFor(), overrides: ['client_secret' => 'wrong'])->assertStatus(401);
    }

    public function test_a_code_is_only_for_the_client_it_was_issued_to()
    {
        $other = $this->makeClient('App B', 'http://b.test');
        $code = $this->signedIn()->codeFor();

        $this->exchange($code, $other, ['redirect_uri' => $this->client->redirect_uris[0]])->assertStatus(400);
    }

    public function test_the_openid_scope_is_required()
    {
        $query = $this->redirectQuery($this->signedIn()->get($this->authorizeUrl(['scope' => 'email'])));

        $this->assertSame('invalid_scope', $query['error']);
        $this->assertSame('the-state', $query['state']);
    }

    public function test_an_unregistered_redirect_uri_is_never_redirected_to()
    {
        $this->signedIn();

        foreach (['http://evil.test/callback', 'http://a.test/callback/../evil', 'http://a.test/callback?x=1', 'http://a.test.evil.test/callback'] as $uri) {
            $response = $this->get($this->authorizeUrl(['redirect_uri' => $uri]));

            $this->assertFalse($response->isRedirect(), "Redirected for {$uri}");
            $this->assertSame('invalid_client', $response->json('error'));
        }
    }

    public function test_the_redirect_uri_is_required()
    {
        $this->signedIn()->get($this->authorizeUrl(['redirect_uri' => null]))
            ->assertStatus(400)->assertJson(['error' => 'invalid_request']);
    }

    public function test_a_guest_is_sent_to_sign_in_and_back()
    {
        $url = $this->authorizeUrl();

        $this->get($url)->assertRedirect(route('login'));
        $this->assertStringContainsString('/oauth/authorize', session('url.intended'));
    }

    public function test_prompt_none_without_a_session_returns_login_required()
    {
        $query = $this->redirectQuery($this->get($this->authorizeUrl(['prompt' => 'none'])));

        $this->assertSame('login_required', $query['error']);
        $this->assertSame('the-state', $query['state']);
    }

    public function test_prompt_none_with_a_session_signs_in_silently()
    {
        $this->assertArrayHasKey('code', $this->redirectQuery($this->signedIn()->get($this->authorizeUrl(['prompt' => 'none']))));
    }

    public function test_prompt_consent_shows_the_consent_page()
    {
        $this->signedIn()->get($this->authorizeUrl(['prompt' => 'consent']))->assertOk()->assertViewIs('oidc.consent');
    }

    public function test_an_inertia_visit_becomes_a_full_page_load()
    {
        $url = $this->authorizeUrl();

        $this->signedIn()->get($url, ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location');
    }

    public function test_a_client_only_gets_the_scopes_it_was_registered_with()
    {
        $limited = $this->makeClient('Limited', 'http://limited.test', scopes: ['openid']);

        $this->signedIn();
        $tokens = $this->exchange($this->codeFor($limited), $limited)->json();
        $claims = $this->verify($tokens['id_token']);

        $this->assertArrayNotHasKey('email', $claims);
        $this->assertArrayNotHasKey('name', $claims);
        $this->userinfo($tokens['access_token'])->assertExactJson(['sub' => $this->storedSubject($limited)]);
    }
}
