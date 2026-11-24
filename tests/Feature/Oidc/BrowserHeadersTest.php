<?php

namespace Tests\Feature\Oidc;

use Illuminate\Testing\TestResponse;
use Lanyard\Clients\Clients;

/**
 * Lanyard's browser pages keep the state, nonce and hints in their URLs to
 * this origin, don't share their window with another site's and are never
 * sniffed; its JSON answers aren't either (OWASP ASVS 5.0 V3.4.4, V3.4.5,
 * V3.4.8). The starter's copies of Lanyard's pages run no script at all.
 */
class BrowserHeadersTest extends OidcTestCase
{
    public function test_every_browser_page_of_lanyards_sends_the_headers()
    {
        $thirdParty = $this->makeClient('App T', 'http://t.test');
        app(Clients::class)->setFirstParty($thirdParty, false);

        $pages = [
            'authorize, on to sign in' => fn () => $this->get($this->authorizeUrl(['login_hint' => 'alice@example.test'])),
            'authorize, refused here' => fn () => $this->get($this->authorizeUrl(['redirect_uri' => 'https://evil.test/callback'])),
            'authorize, back to the client' => fn () => $this->signedIn()->get($this->authorizeUrl()),
            'authorize, the consent page' => fn () => $this->signedIn()->get($this->authorizeUrl(client: $thirdParty)),
            'authorize, posted' => fn () => $this->post('/oauth/authorize', ['client_id' => $this->client->id, 'state' => 's']),
            'logout, asking first' => fn () => $this->signedIn()->get('/oauth/logout'),
            'logout, refused' => fn () => $this->get('/oauth/logout?post_logout_redirect_uri=https://evil.test/'),
            'logout, posted' => fn () => $this->post('/oauth/logout', ['state' => 's']),
            'logout, confirmed' => fn () => $this->signedIn()->post(route('lanyard.logout.confirm'), ['_token' => session()->token()]),
            'consent, answered' => fn () => $this->signedIn()->post(route('lanyard.consent'), ['_token' => session()->token(), 'decision' => 'deny']),
            'access request' => fn () => $this->signedIn()->post(route('lanyard.access-requests'), ['_token' => session()->token()]),
            'agents, revoked' => fn () => $this->signedIn()->post(route('lanyard.agents.revoke'), ['_token' => session()->token(), 'client_id' => 'unknown']),
        ];

        foreach ($pages as $page => $request) {
            $this->assertIsolated($request(), $page);
        }
    }

    public function test_lanyards_json_answers_are_never_sniffed()
    {
        $answers = [
            'discovery' => $this->get('/.well-known/openid-configuration'),
            'jwks' => $this->get('/oauth/jwks'),
            'token, refused' => $this->post('/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $this->client->id, 'client_secret' => 'wrong']),
            'userinfo, no token' => $this->get('/oauth/userinfo'),
            'introspect, refused' => $this->post('/oauth/introspect', ['token' => 'x']),
            'revoke, refused' => $this->post('/oauth/revoke', ['token' => 'x']),
            'directory, no token' => $this->getJson(route('lanyard.directory.users')),
        ];

        foreach ($answers as $what => $response) {
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), $what);
        }
    }

    public function test_the_starters_copies_of_lanyards_pages_allow_their_own_stylesheet_alone()
    {
        $page = $this->signedIn()->get('/oauth/logout')->assertOk()->assertViewIs('oidc.logout')->getContent();

        preg_match('#<style>(.*?)</style>#s', $page, $style);
        preg_match('#<meta http-equiv="Content-Security-Policy" content="([^"]+)">#', $page, $policy);
        $this->assertArrayHasKey(1, $style, 'The page has its stylesheet.');

        $hash = base64_encode(hash('sha256', $style[1] ?? '', true));
        $this->assertSame("default-src 'none'; style-src 'sha256-{$hash}'; base-uri 'none'", $policy[1] ?? null, 'Changed the stylesheet? Put its new hash in the policy.');
        $this->assertLessThan(strpos($page, '<style>'), strpos($page, 'Content-Security-Policy'), 'The policy comes before what it covers.');
    }

    private function assertIsolated(TestResponse $response, string $page): void
    {
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), $page);
        $this->assertSame('same-origin', $response->headers->get('Referrer-Policy'), $page);
        $this->assertSame('same-origin', $response->headers->get('Cross-Origin-Opener-Policy'), $page);
    }
}
