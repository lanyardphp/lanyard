<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Lanyard\Http\Middleware\AnswerSilentRequests;
use Lanyard\Http\Middleware\RefuseCookielessCrossSiteRequests;
use Lanyard\Models\Client;
use Lanyard\Signing\Tokens;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\HostGate;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

/** prompt=none when the host's own middleware answers before Lanyard does (AnswerSilentRequests). */
final class SilentRequestsTest extends TestCase
{
    use SignsIn;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = $this->registerApp('app');
    }

    public function test_a_silent_request_the_host_would_send_elsewhere_gets_interaction_required_with_its_cookies(): void
    {
        $this->host()->signIn(User::fixture());
        config(['host_gate' => 'enroll']);

        $response = $this->authorize(['prompt' => 'none']);

        $this->assertSame(['error' => 'interaction_required', 'state' => 'the-state', 'iss' => app(Tokens::class)->issuer()], $this->errorAt($response));
        $response->assertCookie('host_rotated', 'yes');
    }

    public function test_a_silent_guest_the_host_would_send_elsewhere_gets_login_required(): void
    {
        config(['host_gate' => 'enroll']);

        $this->assertSame('login_required', $this->errorAt($this->authorize(['prompt' => 'none']))['error']);
    }

    public function test_a_request_that_isnt_silent_reaches_the_hosts_page(): void
    {
        $this->host()->signIn(User::fixture());
        config(['host_gate' => 'enroll']);

        $this->authorize()->assertRedirect(HostGate::ENROLL_PATH);
        $this->authorize(['prompt' => ['none']])->assertRedirect(HostGate::ENROLL_PATH);
    }

    public function test_the_host_sending_the_browser_back_to_the_same_request_goes_through(): void
    {
        config(['host_gate' => 'same-request']);
        $url = $this->authorizeUrl(['prompt' => 'none']);

        $this->get($url)->assertRedirect(Request::create($url)->fullUrl());
    }

    public function test_the_hosts_refusals_go_through(): void
    {
        config(['host_gate' => 'forbidden']);

        $this->authorize(['prompt' => 'none'])->assertForbidden();
    }

    public function test_it_answers_for_the_hosts_middleware_and_the_cross_site_refusal_before_the_session_starts(): void
    {
        $middleware = app(Router::class)->gatherRouteMiddleware(Route::getRoutes()->getByName('lanyard.authorize'));

        $answer = array_search(AnswerSilentRequests::class, $middleware, true);
        $refuse = array_search(RefuseCookielessCrossSiteRequests::class, $middleware, true);
        $session = array_search(StartSession::class, $middleware, true);

        $this->assertIsInt($answer);
        $this->assertIsInt($refuse);
        $this->assertIsInt($session);
        $this->assertLessThan($refuse, $answer);
        $this->assertLessThan($session, $refuse);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app->afterResolving(HttpKernel::class, fn (HttpKernel $kernel) => $kernel->appendMiddlewareToGroup('web', HostGate::class));
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return TestResponse<Response>
     */
    private function authorize(array $parameters = []): TestResponse
    {
        return $this->get($this->authorizeUrl($parameters));
    }

    /** @param  array<string, mixed>  $parameters */
    private function authorizeUrl(array $parameters): string
    {
        return route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $this->client->id,
            'redirect_uri' => $this->client->redirect_uris[0],
            'scope' => 'openid',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', 'a-verifier', true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ]);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<int|string, array<mixed>|string> the error the client got, without its description
     */
    private function errorAt(TestResponse $response): array
    {
        $location = (string) $response->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://app.example/callback?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        unset($query['error_description']);

        return $query;
    }
}
