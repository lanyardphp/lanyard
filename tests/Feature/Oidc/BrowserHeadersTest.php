<?php

namespace Tests\Feature\Oidc;

use Illuminate\Testing\TestResponse;
use Lanyard\Clients\Clients;

/**
 * Lanyard's browser pages keep the state, nonce and hints in their URLs to
 * this origin, are never sniffed and keep a popup's opener; its JSON answers
 * aren't sniffed either (OWASP ASVS 5.0 V3.4.4, V3.4.5). The starter's copies of Lanyard's pages run no script at all.
 */
class BrowserHeadersTest extends OidcTestCase
{
    public function test_every_browser_page_of_lanyards_sends_the_headers()
    {
        $thirdParty = $this->makeClient('App T', 'http://t.test');
        app(Clients::class)->setFirstParty($thirdParty, false);

        $redirects = [
            'authorize, on to sign in' => fn () => $this->get($this->authorizeUrl(['login_hint' => 'alice@example.test'])),
            'authorize, back to the client' => fn () => $this->signedIn()->get($this->authorizeUrl()),
            'authorize, silent' => fn () => $this->get($this->authorizeUrl(['prompt' => 'none'])),
            'authorize, posted' => fn () => $this->post('/oauth/authorize', ['client_id' => $this->client->id, 'state' => 's']),
            'logout, posted' => fn () => $this->post('/oauth/logout', ['state' => 's']),
            'logout, confirmed' => fn () => $this->signedIn()->post(route('lanyard.logout.confirm'), ['_token' => session()->token()]),
            'consent, answered' => fn () => $this->signedIn()->post(route('lanyard.consent'), ['_token' => session()->token(), 'decision' => 'deny']),
        ];
        $pages = [
            'authorize, the consent page' => fn () => $this->signedIn()->get($this->authorizeUrl(client: $thirdParty)),
            'logout, asking first' => fn () => $this->signedIn()->get('/oauth/logout'),
            'logout, refused' => fn () => $this->get('/oauth/logout?post_logout_redirect_uri=https://evil.test/'),
        ];

        // An unregistered redirect URI is answered as league's JSON error: no page, no window to keep.
        $refused = $this->assertIsolated($this->get($this->authorizeUrl(['redirect_uri' => 'https://evil.test/callback'])), 'authorize, refused here');
        $this->assertFalse($refused->headers->has('Cross-Origin-Opener-Policy'));

        foreach ($redirects as $what => $request) {
            $response = $this->assertIsolated($request(), $what);
            $this->assertTrue($response->isRedirection(), $what);
            $this->assertFalse($response->headers->has('Cross-Origin-Opener-Policy'), "{$what}: a popup sign in keeps its opener.");
        }

        foreach ($pages as $what => $request) {
            $response = $this->assertIsolated($request(), $what);
            $this->assertFalse($response->isRedirection(), $what);
            $this->assertFalse($response->headers->has('Cross-Origin-Opener-Policy'), "{$what}: a popup sign in keeps its opener.");
        }
    }

    /**
     * An SPA that signs in in a popup (oidc-client-ts signinPopup, MSAL
     * loginPopup) hears back through window.opener: COOP on the consent page
     * would move the popup to a new browsing context group and the sign in
     * would never finish.
     */
    public function test_the_consent_page_keeps_a_popups_opener()
    {
        $thirdParty = $this->makeClient('App T', 'http://t.test');
        app(Clients::class)->setFirstParty($thirdParty, false);

        $response = $this->signedIn()->get($this->authorizeUrl(['prompt' => 'consent'], client: $thirdParty))->assertOk();

        $this->assertStringContainsString('App T', (string) $response->getContent());
        $this->assertFalse($response->headers->has('Cross-Origin-Opener-Policy'));
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'), 'Framing is still refused.');
        $this->assertIsolated($response, 'the consent page');
    }

    /** What the web group answers itself: the CSRF check's 419 and the refusal of another site's request. */
    public function test_what_the_web_group_answers_itself_has_the_headers_too()
    {
        foreach (['logout.confirm', 'consent', 'access-requests', 'agents.revoke'] as $route) {
            $response = $this->checkingCsrfTokens()->signedIn()->post(route("lanyard.{$route}"))->assertStatus(419);
            $this->assertIsolated($response, "{$route}, page expired");
            $this->assertSame('DENY', $response->headers->get('X-Frame-Options'), $route);
        }

        $response = $this->withHeaders(['Sec-Fetch-Site' => 'cross-site'])->post(route('lanyard.consent'))->assertForbidden();
        $this->assertIsolated($response, 'refused from another site');
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
    }

    public function test_the_starters_own_pages_are_never_sniffed()
    {
        $this->assertSame('nosniff', $this->get('/login')->assertOk()->headers->get('X-Content-Type-Options'));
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
        $this->assertSame("default-src 'none'; img-src 'self'; style-src 'sha256-{$hash}'; font-src 'self'; base-uri 'none'", $policy[1] ?? null, 'The policy names the stylesheet the page serves, by its hash.');
        $this->assertLessThan(strpos($page, '<style>'), strpos($page, 'Content-Security-Policy'), 'The policy comes before what it covers.');
    }

    private function assertIsolated(TestResponse $response, string $page): TestResponse
    {
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), $page);
        $this->assertSame('same-origin', $response->headers->get('Referrer-Policy'), $page);

        return $response;
    }
}
