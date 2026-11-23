<?php

namespace Tests\Feature\Oidc;

use Illuminate\Testing\TestResponse;
use Lanyard\Models\Client;

/**
 * The token endpoint and userinfo count requests per client: the client
 * that authenticated, the client a token was issued to. Requests that fail
 * to authenticate count per address instead, so clients behind one address
 * (a NAT) never use up each other's limit, and someone else's failures never
 * hold back a client that authenticates. Every refusal keeps the OAuth error
 * format and says when to try again.
 */
class RateLimitTest extends OidcTestCase
{
    private Client $service;

    private Client $otherService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = $this->makeClient('Service', 'https://service.test', clientCredentials: true);
        $this->otherService = $this->makeClient('Other service', 'https://other.test', clientCredentials: true);
    }

    public function test_a_client_over_its_token_limit_is_refused_whatever_the_grant_until_a_minute_has_passed()
    {
        config(['lanyard.rate_limits.token_per_minute' => 3]);
        $client = $this->makeClient('App C', 'https://c.test', clientCredentials: true);

        $this->signedIn()->exchange($this->codeFor($client), $client)->assertOk();
        $this->clientToken($client)->assertOk();
        $this->clientToken($client)->assertOk();

        $this->assertTooManyTokenRequests($this->clientToken($client));
        $this->assertTooManyTokenRequests($this->exchange($this->codeFor($client), $client));

        $this->travel(61)->seconds();
        $this->clientToken($client)->assertOk();
    }

    public function test_one_clients_token_limit_leaves_other_clients_alone()
    {
        config(['lanyard.rate_limits.token_per_minute' => 2]);

        $this->clientToken($this->service)->assertOk();
        $this->clientToken($this->service)->assertOk();
        $this->assertTooManyTokenRequests($this->clientToken($this->service));

        $this->clientToken($this->otherService)->assertOk();
    }

    public function test_clients_sharing_an_address_are_not_limited_by_how_many_there_are()
    {
        foreach (range(1, 31) as $round) {
            $this->clientToken($this->service)->assertOk();
            $this->clientToken($this->otherService)->assertOk();
        }
    }

    public function test_failed_client_authentication_is_limited_per_address()
    {
        config(['lanyard.rate_limits.failed_authentication_per_minute' => 3]);

        $this->clientToken($this->service, secret: 'not-the-secret')->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
        $this->clientToken($this->service, id: '019a9a00-0000-7000-8000-0000000000ff')->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
        $this->post('/oauth/token', ['grant_type' => 'client_credentials'])->assertBadRequest()->assertJsonPath('error', 'invalid_request');

        $this->assertTooManyTokenRequests($this->clientToken($this->service, secret: 'not-the-secret'));
        $this->assertTooManyTokenRequests($this->clientToken($this->service, id: '019a9a00-0000-7000-8000-0000000000ff'));

        $this->travel(61)->seconds();
        $this->clientToken($this->service, secret: 'not-the-secret')->assertUnauthorized();
    }

    public function test_failures_from_an_address_never_hold_back_a_client_that_authenticates()
    {
        config(['lanyard.rate_limits.failed_authentication_per_minute' => 2]);

        foreach (range(1, 3) as $attempt) {
            $this->clientToken($this->service, secret: 'not-the-secret');
        }

        $this->clientToken($this->service)->assertOk();
        $this->signedIn()->exchange($this->codeFor())->assertOk();
    }

    public function test_a_failed_attempt_never_counts_against_the_client_it_named()
    {
        config(['lanyard.rate_limits.token_per_minute' => 2, 'lanyard.rate_limits.failed_authentication_per_minute' => 10]);

        foreach (range(1, 5) as $attempt) {
            $this->clientToken($this->service, secret: 'not-the-secret')->assertUnauthorized();
        }

        $this->clientToken($this->service)->assertOk();
        $this->clientToken($this->service)->assertOk();
    }

    public function test_a_client_named_in_the_query_string_is_not_the_one_counted()
    {
        config(['lanyard.rate_limits.token_per_minute' => 1]);

        $this->clientToken($this->service)->assertOk();

        $this->assertTooManyTokenRequests($this->post('/oauth/token?client_id='.$this->otherService->id, [
            'grant_type' => 'client_credentials',
            'client_id' => $this->service->id,
            'client_secret' => self::SECRET,
        ]));
        $this->assertTooManyTokenRequests($this->withBasicAuth($this->service->id, self::SECRET)
            ->post('/oauth/token?client_id='.$this->otherService->id, ['grant_type' => 'client_credentials']));
    }

    public function test_one_token_cant_use_up_its_clients_userinfo_limit()
    {
        config(['lanyard.rate_limits.userinfo_per_minute' => 3, 'lanyard.rate_limits.userinfo_per_token_per_minute' => 2]);
        $stolen = $this->signedIn()->exchange($this->codeFor())->json('access_token');
        $someoneElses = $this->signedIn()->exchange($this->codeFor())->json('access_token');

        $this->userinfo($stolen)->assertOk();
        $this->userinfo($stolen)->assertOk();
        $this->assertRetryAfter($this->userinfo($stolen)->assertTooManyRequests());

        $this->userinfo($someoneElses)->assertOk();
    }

    public function test_userinfo_is_limited_per_client_the_token_was_issued_to()
    {
        config(['lanyard.rate_limits.userinfo_per_minute' => 2]);
        $appB = $this->makeClient('App B', 'https://b.test');
        $tokenA = $this->signedIn()->exchange($this->codeFor())->json('access_token');
        $otherTokenA = $this->signedIn()->exchange($this->codeFor())->json('access_token');
        $tokenB = $this->signedIn()->exchange($this->codeFor($appB), $appB)->json('access_token');

        $this->userinfo($tokenA)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withoutToken()->post('/oauth/userinfo', ['access_token' => $otherTokenA])->assertOk();

        $refused = $this->userinfo($otherTokenA)->assertTooManyRequests();
        $this->assertSame('Bearer error="invalid_request", error_description="'.$refused->json('error_description').'"', $refused->headers->get('WWW-Authenticate'));
        $this->assertRetryAfter($refused);
        $refused->assertJsonPath('error', 'invalid_request');

        $this->userinfo($tokenB)->assertOk();

        $this->travel(61)->seconds();
        $this->userinfo($tokenA)->assertOk();
    }

    public function test_invalid_access_tokens_at_userinfo_are_limited_per_address_and_never_hold_back_a_valid_one()
    {
        config(['lanyard.rate_limits.failed_authentication_per_minute' => 2, 'lanyard.rate_limits.userinfo_per_minute' => 1]);
        $token = $this->signedIn()->exchange($this->codeFor())->json('access_token');

        $this->userinfo('not-a-token')->assertUnauthorized();
        $this->userinfo($token.'x')->assertUnauthorized();
        $this->userinfo('not-a-token')->assertTooManyRequests()->assertHeader('WWW-Authenticate');

        $this->userinfo($token)->assertOk();
    }

    private function clientToken(Client $client, string $secret = self::SECRET, ?string $id = null): TestResponse
    {
        return $this->post('/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $id ?? $client->id,
            'client_secret' => $secret,
        ]);
    }

    private function assertTooManyTokenRequests(TestResponse $response): void
    {
        $response->assertTooManyRequests()
            ->assertJsonPath('error', 'invalid_request')
            ->assertJsonPath('error_description', fn (string $description) => str_starts_with($description, 'Too many requests'))
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertRetryAfter($response);
    }

    private function assertRetryAfter(TestResponse $response): void
    {
        $seconds = (int) $response->headers->get('Retry-After');

        $this->assertGreaterThanOrEqual(1, $seconds);
        $this->assertLessThanOrEqual(60, $seconds);
    }
}
