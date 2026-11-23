<?php

namespace Tests\Feature\Oidc;

use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Lanyard\Http\Middleware\ValidateToken;

/**
 * Every route that takes a bearer token refuses one as RFC 6750 3 says,
 * whatever the request accepts, and never with the login page: a 401 with a
 * Bearer challenge, whose error is invalid_token for a token that doesn't
 * check out and which has no error code when no token came at all (3.1),
 * and a 403 insufficient_scope for a token without the scope it needs.
 */
class BearerTokenErrorsTest extends OidcTestCase
{
    private const string INVALID_TOKEN = 'Bearer error="invalid_token", error_description="The access token is invalid, expired or revoked, or not meant for this resource."';

    /** What a browser, a JSON client and a client that says nothing accept. */
    private const array ACCEPTS = ['text/html,application/xhtml+xml', 'application/json', null];

    public function test_every_route_that_takes_a_bearer_token_challenges_a_request_without_one()
    {
        $routes = $this->routesTakingBearerTokens();

        foreach (['lanyard.userinfo', 'lanyard.directory.users', 'lanyard.directory.invites'] as $name) {
            $this->assertContains($name, $routes->keys(), "{$name} doesn't take a bearer token");
        }

        foreach ($routes as $name => $route) {
            foreach (self::ACCEPTS as $accept) {
                $response = $this->callRoute($route, accept: $accept);

                $response->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer realm="https://idp.example"');
                $this->assertSame('', $response->getContent(), "{$name} said why, though no token came (RFC 6750 3.1)");
            }
        }
    }

    public function test_every_route_that_takes_a_bearer_token_refuses_one_that_doesnt_check_out()
    {
        foreach ($this->routesTakingBearerTokens() as $route) {
            foreach (self::ACCEPTS as $accept) {
                $this->callRoute($route, token: 'not-a-token', accept: $accept)
                    ->assertUnauthorized()
                    ->assertHeader('WWW-Authenticate', self::INVALID_TOKEN)
                    ->assertJsonPath('error', 'invalid_token');
            }
        }
    }

    public function test_userinfo_refuses_a_revoked_or_expired_token_as_invalid_without_sending_anyone_to_log_in()
    {
        $revoked = $this->signedIn()->exchange($this->codeFor())->json('access_token');
        $expiring = $this->signedIn()->exchange($this->codeFor())->json('access_token');
        DB::table('lanyard_access_tokens')->where('id', Str::before($revoked, '.'))->update(['revoked' => true]);

        $this->assertUserinfoRefusesAsInvalid($revoked);

        $this->travel(61)->minutes();
        $this->assertUserinfoRefusesAsInvalid($expiring);
    }

    public function test_the_directory_refuses_a_users_token_as_invalid_there()
    {
        $userToken = $this->signedIn()->exchange($this->codeFor())->json('access_token');
        $this->app['auth']->forgetGuards();

        $this->withToken($userToken)->get('/api/directory/users?sub[]=x')
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', self::INVALID_TOKEN);
    }

    public function test_the_directory_refuses_a_token_without_its_scope_as_insufficient_and_names_the_scope()
    {
        $client = $this->makeClient('App C', 'http://c.test', clientCredentials: true);
        $token = $this->post('/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $client->id, 'client_secret' => self::SECRET])
            ->assertOk()->json('access_token');

        foreach (['get' => '/api/directory/users?sub[]=x', 'post' => '/api/directory/invites'] as $method => $uri) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->{$method}($uri)
                ->assertForbidden()
                ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="'.($method === 'get' ? 'directory.read' : 'directory.invite').'"')
                ->assertJsonPath('error', 'insufficient_scope');
        }
    }

    /**
     * Every route behind auth:api or one of Passport's token middleware.
     *
     * @return Collection<string, Route>
     */
    private function routesTakingBearerTokens(): Collection
    {
        return collect(Router::getRoutes()->getRoutes())
            ->filter(fn (Route $route) => collect($route->gatherMiddleware())->contains(
                fn (mixed $middleware) => $middleware === 'auth:api' || is_string($middleware) && is_subclass_of(Str::before($middleware, ':'), ValidateToken::class),
            ))
            ->keyBy(fn (Route $route) => (string) $route->getName());
    }

    /** In the Authorization header and in a form body, by a client that doesn't ask for JSON. */
    private function assertUserinfoRefusesAsInvalid(string $token): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->get('/oauth/userinfo')
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', self::INVALID_TOKEN);

        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->post('/oauth/userinfo', ['access_token' => $token])
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', self::INVALID_TOKEN);
    }

    private function callRoute(Route $route, ?string $token = null, ?string $accept = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $server = array_filter([
            'HTTP_AUTHORIZATION' => $token === null ? null : "Bearer {$token}",
            'HTTP_ACCEPT' => $accept,
        ]);

        return $this->call($route->methods()[0], '/'.$route->uri(), server: $server);
    }
}
