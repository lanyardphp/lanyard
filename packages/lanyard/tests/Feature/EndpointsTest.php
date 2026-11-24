<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Foundation\Application;
use Lanyard\Signing\SigningKeys;
use Lanyard\Tests\Fixtures\RefusesItself;
use Lanyard\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;

final class EndpointsTest extends TestCase
{
    public function test_a_posted_authorize_or_logout_request_is_sent_on_as_its_get_without_a_session(): void
    {
        foreach (['authorize', 'logout'] as $endpoint) {
            $response = $this->post("/oidc/{$endpoint}", ['client_id' => 'app', 'state' => 'the-state']);

            $response->assertStatus(303)->assertRedirect(route("lanyard.{$endpoint}", ['client_id' => 'app', 'state' => 'the-state']));
            $this->assertSame([], $response->headers->getCookies(), 'No session cookie to replace the browser\'s.');
        }
    }

    public function test_the_browser_pages_may_not_be_framed(): void
    {
        foreach ([route('lanyard.authorize'), route('lanyard.logout')] as $page) {
            $this->get($page)
                ->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");
        }
    }

    /**
     * Their URLs carry state, nonce and the hints: never in another origin's
     * Referer, redirects included (OWASP ASVS 5.0 V3.4.4, V3.4.5, V3.4.8).
     * Their pages keep other sites' windows out (COOP), but a redirect
     * doesn't carry it, or a popup sign in would lose its opener.
     */
    public function test_the_browser_pages_keep_their_urls_and_windows_to_themselves(): void
    {
        $redirects = [
            'logout, on' => $this->get(route('lanyard.logout')),
            'logout, confirmed' => $this->post(route('lanyard.logout.confirm')),
            'consent' => $this->post(route('lanyard.consent')),
            'access request' => $this->post(route('lanyard.access-requests')),
            'agents, revoked' => $this->post(route('lanyard.agents.revoke')),
            'authorize, posted' => $this->post('/oidc/authorize', ['client_id' => 'app']),
            'logout, posted' => $this->post('/oidc/logout', ['state' => 'the-state']),
        ];
        $pages = [
            'logout, refused' => $this->get(route('lanyard.logout', ['post_logout_redirect_uri' => 'https://evil.example/'])),
        ];

        foreach ([...$redirects, ...$pages] as $what => $response) {
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), $what);
            $this->assertSame('same-origin', $response->headers->get('Referrer-Policy'), $what);
        }

        foreach ($redirects as $what => $response) {
            $this->assertTrue($response->isRedirection(), $what);
            $this->assertFalse($response->headers->has('Cross-Origin-Opener-Policy'), $what);
        }

        foreach ($pages as $what => $response) {
            $response->assertStatus(400)->assertHeader('Content-Type', 'text/html; charset=utf-8');
            $this->assertSame('same-origin', $response->headers->get('Cross-Origin-Opener-Policy'), $what);
        }
    }

    /** What the host's own middleware answers comes back through the headers too. */
    #[DefineEnvironment('withHostMiddlewareThatRefuses')]
    public function test_an_answer_the_hosts_middleware_makes_itself_has_the_headers(): void
    {
        foreach (['consent' => $this->post(route('lanyard.consent')), 'authorize' => $this->get(route('lanyard.authorize'))] as $what => $response) {
            $response->assertStatus(419);
            $this->assertSame('DENY', $response->headers->get('X-Frame-Options'), $what);
            $this->assertSame('same-origin', $response->headers->get('Referrer-Policy'), $what);
            $this->assertSame('same-origin', $response->headers->get('Cross-Origin-Opener-Policy'), $what);
        }
    }

    protected function withHostMiddlewareThatRefuses(Application $app): void
    {
        $app['config']->set('lanyard.routes.middleware', ['web', RefusesItself::class]);
    }

    public function test_no_answer_of_lanyards_is_sniffed(): void
    {
        app(SigningKeys::class)->rotate();

        $responses = [
            'discovery' => $this->get('/.well-known/openid-configuration'),
            'oauth metadata' => $this->get('/.well-known/oauth-authorization-server'),
            'ssf configuration' => $this->get('/.well-known/ssf-configuration'),
            'jwks' => $this->get('/oidc/jwks'),
            'token' => $this->post('/oidc/token'),
            'revoke' => $this->post('/oidc/revoke'),
            'introspect' => $this->post('/oidc/introspect'),
            'userinfo' => $this->get('/oidc/userinfo'),
            'signals' => $this->post('/oidc/signals'),
            'ssf stream' => $this->get('/oidc/ssf/stream'),
        ];

        foreach ($responses as $what => $response) {
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), $what);
        }
    }

    /** No script, no image, no <base>: the one stylesheet, by its hash. */
    public function test_lanyards_own_pages_allow_their_stylesheet_alone(): void
    {
        $page = view('lanyard::error', ['appName' => 'IdP', 'homeUrl' => 'https://idp.example/', 'reason' => 'No.'])->render();

        preg_match('#<style>(.*?)</style>#s', $page, $style);
        preg_match('#<meta http-equiv="Content-Security-Policy" content="([^"]+)">#', $page, $policy);
        $this->assertArrayHasKey(1, $style, 'The page has its stylesheet.');

        $hash = base64_encode(hash('sha256', $style[1] ?? '', true));
        $this->assertSame("default-src 'none'; img-src 'self'; style-src 'sha256-{$hash}'; base-uri 'none'", $policy[1] ?? null, 'Changed the stylesheet? Put its new hash in the policy.');
        $this->assertLessThan(strpos($page, '<style>'), strpos($page, 'Content-Security-Policy'), 'The policy comes before what it covers.');
    }

    public function test_discovery_names_lanyards_endpoints_on_the_issuer(): void
    {
        app(SigningKeys::class)->rotate();

        $this->getJson('/.well-known/openid-configuration')->assertOk()->assertJson([
            'issuer' => 'https://idp.example',
            'authorization_endpoint' => 'https://idp.example/oidc/authorize',
            'token_endpoint' => 'https://idp.example/oidc/token',
            'jwks_uri' => 'https://idp.example/oidc/jwks',
            'scopes_supported' => ['openid', 'email', 'profile', 'groups', 'mcp:use', 'ssf.read', 'ssf.manage'],
            'acr_values_supported' => ['low', 'high'],
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }
}
