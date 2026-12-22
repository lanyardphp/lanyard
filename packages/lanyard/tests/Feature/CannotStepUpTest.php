<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Testing\TestResponse;
use Lanyard\Contracts\Assurance;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\HostThatCannotStepUp;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * A host that can't step the session up to what an authorize request asks
 * (Assurance::stepUp() throws CannotStepUp) sends the person back to the
 * client with access_denied, as OIDC Core 3.1.2.6 says for an
 * authentication that failed, rather than leaving them on an error page at
 * the provider. The description says nothing about the account.
 */
final class CannotStepUpTest extends TestCase
{
    use SignsIn;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(Assurance::class, new HostThatCannotStepUp($this->host()));
        $this->client = $this->registerApp('app');
        $this->host()->signIn(User::fixture());
    }

    public function test_a_level_the_host_cant_step_up_to_sends_access_denied_to_the_client(): void
    {
        $response = $this->authorize(['acr_values' => 'high']);

        $this->assertSame('https://app.example/callback', strtok((string) $response->headers->get('Location'), '?'));
        $this->assertSame([
            'error' => 'access_denied',
            'error_description' => 'The person could not be verified as this request asks.',
            'state' => 'the-state',
            'iss' => config('app.url'),
        ], $this->redirectQuery($response));
        $this->assertSame(0, AuthCode::query()->count());
    }

    public function test_a_max_age_the_host_cant_step_up_for_sends_access_denied_to_the_client(): void
    {
        $this->travel(2)->minutes();

        $this->assertSame('access_denied', $this->redirectQuery($this->authorize(['max_age' => '60']))['error'] ?? null);
    }

    public function test_a_silent_request_still_gets_login_required(): void
    {
        $this->assertSame('login_required', $this->redirectQuery($this->authorize(['acr_values' => 'high', 'prompt' => 'none']))['error'] ?? null);
    }

    public function test_a_session_that_meets_the_request_gets_its_code(): void
    {
        $this->authorize(['acr_values' => 'low'])->assertRedirectContains('code=');
    }

    /**
     * @param  array<string, string>  $parameters
     * @return TestResponse<Response>
     */
    private function authorize(array $parameters): TestResponse
    {
        return $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $this->client->id,
            'redirect_uri' => $this->client->redirect_uris[0],
            'scope' => 'openid',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ]))->assertRedirect();
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<array-key, mixed>
     */
    private function redirectQuery(TestResponse $response): array
    {
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query;
    }
}
