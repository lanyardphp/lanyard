<?php

namespace Lanyard\Tests\Feature;

use Lanyard\Signing\SigningKeys;
use Lanyard\Tests\TestCase;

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
