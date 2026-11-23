<?php

namespace Tests\Feature\Oidc;

use Illuminate\Testing\TestResponse;

/**
 * No page of the provider may be shown in a frame: signing in, the
 * authorize request's own pages and the logout question are what a page on
 * another site would line its buttons up over.
 */
class FrameProtectionTest extends OidcTestCase
{
    public function test_no_page_of_the_provider_may_be_framed()
    {
        $pages = [
            'login' => fn () => $this->get('/login'),
            'authorize, on to sign in' => fn () => $this->get($this->authorizeUrl()),
            'authorize, refused here' => fn () => $this->get($this->authorizeUrl(['redirect_uri' => 'https://evil.test/callback'])),
            'authorize, back to the client' => fn () => $this->signedIn()->get($this->authorizeUrl()),
            'logout, asking first' => fn () => $this->signedIn()->get('/oauth/logout'),
            'logout, refused' => fn () => $this->get('/oauth/logout?post_logout_redirect_uri=https://evil.test/'),
        ];

        foreach ($pages as $page => $request) {
            $this->assertMayNotBeFramed($request(), $page);
        }
    }

    private function assertMayNotBeFramed(TestResponse $response, string $page): void
    {
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'), $page);
        $this->assertContains("frame-ancestors 'none'", $response->headers->all('Content-Security-Policy'), $page);
    }
}
