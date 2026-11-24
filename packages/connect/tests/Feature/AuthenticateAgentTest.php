<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Lanyard\Connect\AgentTokens;
use Lanyard\Connect\ConnectMisconfigured;
use Lanyard\Connect\Http\Middleware\AuthenticateAgent;
use Lanyard\Connect\Providers;
use Lanyard\Connect\ShadowUsers;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\Fixtures\User;
use Lanyard\Connect\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateAgentTest extends TestCase
{
    private const string RESOURCE = 'https://app.example/mcp';

    private const string METADATA = 'resource_metadata="https://app.example/.well-known/oauth-protected-resource/mcp"';

    private const string INTROSPECTION = 'https://idp.example/introspect';

    /** @var list<array<string, mixed>> what introspection answers next, one per call; then inactive */
    private array $answers = [];

    /** Introspection's status: anything but 200 answers an error. */
    private int $status = 200;

    protected function setUp(): void
    {
        parent::setUp();

        $idp = new FakeIdp;
        $idp->metadata['introspection_endpoint'] = self::INTROSPECTION;
        config(['lanyard-connect.agents.resource' => self::RESOURCE]);

        Http::fake([self::INTROSPECTION => fn () => $this->status === 200
            ? Http::response(array_shift($this->answers) ?? ['active' => false])
            : Http::response(['error' => 'refused'], $this->status, $this->status === 429 ? ['Retry-After' => '17'] : [])]);
    }

    protected function defineRoutes($router): void
    {
        Route::post('/mcp', fn (Request $request) => ['user' => auth()->id(), 'agent' => $request->attributes->get(AuthenticateAgent::AGENT)])
            ->middleware(AuthenticateAgent::class);
    }

    /**
     * An active answer for an agent's token at app.example's MCP server.
     *
     * @param  array<string, mixed>  $claims  merged over it
     * @return array<string, mixed>
     */
    private function active(array $claims = []): array
    {
        return [
            'active' => true,
            'iss' => 'https://idp.example',
            'sub' => 'pairwise-sub-1',
            'aud' => self::RESOURCE,
            'client_id' => 'agent-1',
            'scope' => 'mcp:use',
            'iat' => now()->getTimestamp(),
            'exp' => now()->getTimestamp() + 300,
            ...$claims,
        ];
    }

    /** @return TestResponse<Response> */
    private function callMcp(?string $token = 'agent-token'): TestResponse
    {
        return $this->postJson('/mcp', [], $token === null ? [] : ['Authorization' => "Bearer {$token}"]);
    }

    private function introspections(): int
    {
        return Http::recorded(fn (HttpRequest $request) => $request->url() === self::INTROSPECTION)->count();
    }

    #[Test]
    public function a_request_without_a_token_is_challenged_without_an_error_code(): void
    {
        $this->callMcp(null)
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", scope="mcp:use", '.self::METADATA);

        $this->assertSame(0, $this->introspections());
    }

    #[Test]
    public function an_inactive_token_is_an_invalid_token(): void
    {
        $this->answers = [['active' => false]];

        $this->callMcp()
            ->assertUnauthorized()
            ->assertExactJson(['error' => 'invalid_token'])
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", error="invalid_token", scope="mcp:use", '.self::METADATA);

        $this->assertSame(0, User::count());
    }

    #[Test]
    public function it_introspects_as_this_apps_client(): void
    {
        $this->answers = [$this->active()];

        $this->callMcp()->assertOk();

        Http::assertSent(fn (HttpRequest $request) => $request->url() === self::INTROSPECTION
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('client-a:secret-a'))
            && $request->data() === ['token' => 'agent-token', 'token_type_hint' => 'access_token']);
    }

    #[Test]
    public function a_token_for_another_resource_is_an_invalid_token_whatever_the_request_says(): void
    {
        $this->answers = [
            $this->active(['aud' => 'https://other.example/mcp']),
            $this->active(['aud' => 'http://localhost/mcp']),
            $this->active(['aud' => [self::RESOURCE.'/']]),
        ];

        foreach ($this->answers as $ignored) {
            $this->callMcp()->assertUnauthorized()->assertExactJson(['error' => 'invalid_token']);
        }

        $this->assertSame(0, User::count());
    }

    #[Test]
    public function an_answer_from_another_issuer_without_a_subject_or_past_its_exp_is_an_invalid_token(): void
    {
        $this->answers = [
            $this->active(['iss' => 'https://other.example']),
            $this->active(['sub' => '']),
            $this->active(['exp' => null]),
            $this->active(['exp' => now()->getTimestamp()]),
        ];

        foreach ($this->answers as $ignored) {
            $this->callMcp()->assertUnauthorized()->assertExactJson(['error' => 'invalid_token']);
        }
    }

    #[Test]
    public function a_token_without_mcp_use_has_insufficient_scope(): void
    {
        $this->answers = [$this->active(['scope' => 'openid mcp:read']), $this->active(['scope' => null])];

        foreach ($this->answers as $ignored) {
            $this->callMcp()
                ->assertForbidden()
                ->assertExactJson(['error' => 'insufficient_scope'])
                ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", error="insufficient_scope", scope="mcp:use", '.self::METADATA);
        }

        $this->assertSame(0, User::count());
    }

    #[Test]
    public function an_active_token_signs_its_persons_shadow_user_in_for_the_request_created_on_first_use(): void
    {
        $this->answers = [$this->active(['scope' => 'openid mcp:use']), $this->active(['client_id' => 'agent-2'])];

        $first = $this->callMcp('token-1')->assertOk();
        $shadow = User::query()->sole()->getKey();
        $first->assertExactJson(['user' => $shadow, 'agent' => ['client_id' => 'agent-1', 'scopes' => ['openid', 'mcp:use']]]);
        $this->app['auth']->forgetGuards();
        $this->callMcp('token-2')->assertOk()->assertExactJson(['user' => $shadow, 'agent' => ['client_id' => 'agent-2', 'scopes' => ['mcp:use']]]);

        $this->assertSame(1, User::count());
        $this->assertEquals($shadow, app(ShadowUsers::class)->idOf(app(Providers::class)->named(), 'pairwise-sub-1'));
        $this->assertSame([], session()->all(), 'nothing goes into a session');
    }

    #[Test]
    public function an_answer_is_reused_for_less_than_30_seconds(): void
    {
        $this->freezeTime();
        $this->answers = [$this->active(), $this->active()];

        $this->callMcp()->assertOk();
        $this->travel(29)->seconds();
        $this->callMcp()->assertOk();
        $this->assertSame(1, $this->introspections());

        $this->travel(1)->seconds();
        $this->callMcp()->assertOk();
        $this->assertSame(2, $this->introspections());
    }

    #[Test]
    public function an_answer_is_never_reused_past_the_tokens_exp(): void
    {
        $this->freezeTime();
        $this->answers = [$this->active(['exp' => now()->getTimestamp() + 10])];

        $this->callMcp()->assertOk();
        $this->travel(9)->seconds();
        $this->callMcp()->assertOk();
        $this->travel(1)->seconds();
        $this->callMcp()->assertUnauthorized();

        $this->assertSame(2, $this->introspections());
    }

    #[Test]
    public function inactive_answers_and_refusals_by_the_provider_are_not_kept(): void
    {
        $this->answers = [$this->active(['active' => false]), $this->active()];

        $this->callMcp()->assertUnauthorized();
        $this->callMcp()->assertOk();

        $this->status = 401;
        $this->callMcp('another-token')->assertServerError();
        $this->assertNull(Cache::get(AgentTokens::key('another-token')));
    }

    #[Test]
    public function the_cache_is_keyed_by_the_tokens_sha256_and_never_holds_the_token(): void
    {
        $this->answers = [$this->active()];

        $this->callMcp('secret-agent-token')->assertOk();

        $key = 'lanyard-connect.agents.'.hash('sha256', 'secret-agent-token');
        $this->assertSame($key, AgentTokens::key('secret-agent-token'));
        $this->assertSame('agent-1', Cache::get($key)['claims']['client_id']);
        $this->assertStringNotContainsString('secret-agent-token', serialize(Cache::get($key)));
    }

    #[Test]
    public function forgetting_a_person_asks_again_about_their_cached_tokens(): void
    {
        $this->answers = [$this->active(), $this->active(['sub' => 'someone-else']), ['active' => false]];
        $provider = app(Providers::class)->named();

        $this->callMcp('token-1')->assertOk();
        $this->callMcp('token-2')->assertOk();
        $this->travel(5)->seconds();
        app(AgentTokens::class)->forget($provider, 'pairwise-sub-1');

        $this->callMcp('token-2')->assertOk();
        $this->assertSame(2, $this->introspections(), "another person's answer stays");
        $this->callMcp('token-1')->assertUnauthorized();
        $this->assertSame(3, $this->introspections());
    }

    #[Test]
    public function a_provider_that_cant_answer_is_not_the_tokens_fault(): void
    {
        $this->status = 503;

        $this->callMcp()->assertServerError();
    }

    /** A limit at the provider, or a provider down, says nothing about the token: the agent gets told to try again, not a 500. */
    #[Test]
    public function a_provider_that_is_limiting_this_app_or_cant_be_reached_is_a_503(): void
    {
        $this->status = 429;
        $this->callMcp()->assertServiceUnavailable()->assertHeader('Retry-After', '17');

        $this->status = 503;
        $this->callMcp()->assertServiceUnavailable();
    }

    #[Test]
    public function it_needs_an_https_resource(): void
    {
        $this->withoutExceptionHandling();

        foreach ([null, 'http://app.example/mcp'] as $resource) {
            config(['lanyard-connect.agents.resource' => $resource]);

            try {
                $this->callMcp();
                $this->fail('No exception for '.var_export($resource, true));
            } catch (ConnectMisconfigured $exception) {
                $this->assertStringContainsString("Set 'agents.resource' in config/lanyard-connect.php (OIDC_MCP_RESOURCE)", $exception->getMessage());
            }
        }
    }
}
