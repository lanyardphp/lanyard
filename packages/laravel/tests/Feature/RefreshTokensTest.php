<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Testing\TestResponse;
use Lanyard\Clients\Clients;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;
use Lanyard\Models\Client;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refresh asks whether the host's session is still alive and never keeps
 * it alive: an app refreshing its tokens doesn't stop the person's session
 * idling out, and once it has, the refresh is refused.
 */
final class RefreshTokensTest extends TestCase
{
    use SignsIn;

    /** Times are compared to the second: a request that crosses one mustn't fail the test. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    public function test_refreshing_keeps_no_session_alive_and_one_that_idled_out_refuses_the_refresh(): void
    {
        config(['session.lifetime' => 30]);
        $app = $this->registerApp('app');
        app(Clients::class)->setRefreshTokens($app, true);
        $this->signIn(User::fixture('Ada'));
        $refreshToken = $this->refreshTokenFor($app);

        $this->travel(20)->minutes();
        $refreshed = $this->refresh($app, $refreshToken)->assertOk()->json('refresh_token');
        $this->travel(12)->minutes();

        $this->refresh($app, $refreshed)->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
    }

    private function refreshTokenFor(Client $client): string
    {
        $location = (string) $this->get($this->authorizeUrl($client))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return (string) $this->post(route('lanyard.token'), [
            'grant_type' => 'authorization_code',
            'code' => $query['code'] ?? '',
            'redirect_uri' => $client->redirect_uris[0],
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
            'code_verifier' => self::VERIFIER,
        ])->assertOk()->json('refresh_token');
    }

    /** @return TestResponse<Response> */
    private function refresh(Client $client, string $refreshToken): TestResponse
    {
        return $this->post(route('lanyard.token'), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
        ]);
    }
}
