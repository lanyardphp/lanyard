<?php

namespace Tests\Feature\Oidc;

use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Testing\TestResponse;
use Lanyard\Http\Middleware\RefuseCookielessCrossSiteRequests;

/**
 * The IdP's session cookie is SameSite=Lax, so a browser leaves it off every
 * request from another site except a top-level GET navigation. A session
 * started for such a request would answer with a new cookie that replaces
 * the browser's, signing it out of the IdP while its Keyring session (and
 * every app's session tied to it) lives on.
 */
class CrossSiteRequestsTest extends OidcTestCase
{
    /** What a browser sends with a top-level navigation from another site's page: a link followed, a form posted. */
    private const array NAVIGATION_FROM_ANOTHER_SITE = ['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'];

    public function test_every_route_with_a_session_refuses_requests_from_other_sites_before_the_session_starts()
    {
        $router = app(Router::class);
        $checked = [];

        foreach ($router->getRoutes() as $route) {
            $middleware = $router->gatherRouteMiddleware($route);
            $session = array_search(StartSession::class, $middleware, true);

            if ($session === false) {
                continue;
            }

            $refusal = array_search(RefuseCookielessCrossSiteRequests::class, $middleware, true);
            $this->assertIsInt($refusal, "{$route->uri()} starts a session without refusing requests from other sites first");
            $this->assertLessThan($session, $refusal, "{$route->uri()} starts its session before refusing requests from other sites");
            $checked[] = $route->getName();
        }

        $this->assertContains('login.store', $checked);
        $this->assertContains('logout', $checked);
        $this->assertContains('profile.destroy', $checked);
        $this->assertContains('lanyard.logout.confirm', $checked);
        $this->assertContains('lanyard.authorize', $checked);
    }

    public function test_the_endpoints_other_sites_post_to_send_the_browser_on_by_get_without_a_session()
    {
        $parameters = ['client_id' => $this->client->id, 'post_logout_redirect_uri' => 'http://a.test/', 'state' => 'bye'];

        $endpoints = [
            'lanyard.logout' => fn () => $this->withHeaders(self::NAVIGATION_FROM_ANOTHER_SITE)->post('/oauth/logout', $parameters),
            'lanyard.authorize' => fn () => $this->withHeaders(self::NAVIGATION_FROM_ANOTHER_SITE)->post('/oauth/authorize', $parameters),
        ];

        foreach ($endpoints as $route => $post) {
            $response = $post()->assertStatus(303)->assertRedirect(route($route, $parameters));

            $this->assertSame([], $response->headers->getCookies(), $route);
        }
    }

    public function test_state_changing_requests_from_other_sites_are_refused_before_the_session_starts()
    {
        $requests = [
            'signing out' => fn () => $this->post(route('logout')),
            'signing in' => fn () => $this->post(route('login.store'), ['email' => 'alice@example.test', 'password' => 'password']),
            'confirming a logout' => fn () => $this->post(route('lanyard.logout.confirm')),
            'changing the profile' => fn () => $this->post(route('profile.update'), ['_method' => 'PATCH', 'name' => 'Mallory']),
            'deleting the account' => fn () => $this->post(route('profile.destroy'), ['_method' => 'DELETE']),
        ];

        foreach ($requests as $request => $send) {
            $this->signedIn()->withHeaders(self::NAVIGATION_FROM_ANOTHER_SITE);

            $this->assertRefusedWithoutASession($send(), $request);
            $this->assertAuthenticatedAs($this->user);
        }

        $this->assertSame('Alice Example', $this->user->fresh()?->name);
    }

    public function test_requests_from_other_sites_that_are_not_top_level_navigations_are_refused_too()
    {
        $requests = [
            'an image' => ['Sec-Fetch-Mode' => 'no-cors', 'Sec-Fetch-Dest' => 'image'],
            'a frame' => ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'iframe'],
            'a fetch' => ['Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty'],
        ];

        foreach ($requests as $request => $headers) {
            $response = $this->withHeaders(['Sec-Fetch-Site' => 'cross-site', ...$headers])->get($this->authorizeUrl());

            $this->assertRefusedWithoutASession($response, $request);
        }
    }

    public function test_a_browser_without_fetch_metadata_is_known_by_the_origin_of_its_post()
    {
        foreach (['https://evil.test', 'null'] as $origin) {
            $this->signedIn()->withHeaders(['Origin' => $origin]);

            $this->assertRefusedWithoutASession($this->post(route('logout')), $origin);
            $this->assertAuthenticatedAs($this->user);
        }

        $this->signedIn()->withHeaders(['Origin' => url('/')])->post(route('logout'))->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_a_top_level_navigation_from_another_site_still_starts_a_session()
    {
        // A relying party sends the browser here to sign in: the one kind of
        // request from another site that carries the IdP's cookies.
        $this->withHeaders(self::NAVIGATION_FROM_ANOTHER_SITE)->get($this->authorizeUrl())
            ->assertRedirect(route('login'))
            ->assertCookie((string) config('session.cookie'));

        $this->assertArrayHasKey('code', $this->redirectQuery($this->signedIn()->withHeaders(self::NAVIGATION_FROM_ANOTHER_SITE)->get($this->authorizeUrl())));
    }

    public function test_requests_from_this_site_go_on_to_the_csrf_check_as_before()
    {
        $this->checkingCsrfTokens();

        foreach (['same-site', 'none'] as $site) {
            $this->signedIn()->withHeaders(['Sec-Fetch-Site' => $site])->post(route('logout'))
                ->assertStatus(419)
                ->assertCookie((string) config('session.cookie'));
            $this->assertAuthenticatedAs($this->user);

            $this->post(route('logout'), ['_token' => session()->token()])->assertRedirect('/');
            $this->assertGuest();
        }

        // Laravel's own check takes the browser's word for a same-origin request.
        $this->signedIn()->withHeaders(['Sec-Fetch-Site' => 'same-origin'])->post(route('logout'))->assertRedirect('/');
        $this->assertGuest();
    }

    private function assertRefusedWithoutASession(TestResponse $response, string $request): void
    {
        $this->assertSame(403, $response->getStatusCode(), $request);
        $this->assertSame([], $response->headers->getCookies(), $request);
    }
}
