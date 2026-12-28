<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\Exceptions;
use Lanyard\Models\SigningKey;
use Lanyard\Signing\NoCurrentSigningKey;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Before the first lanyard:keys:rotate there is no signing key, so league's
 * server can't be built (Servers). The token endpoint answers server_error
 * as RFC 6749 5.2 says, whatever the client accepts, the authorization
 * endpoint shows its error page without sending the browser to a redirect
 * URI nothing checked, and the host's log names the command. The endpoints
 * that need no key answer as they always do.
 */
final class NoSigningKeyTest extends TestCase
{
    use SignsIn;

    protected function setUp(): void
    {
        parent::setUp();

        SigningKey::query()->delete();
        Exceptions::fake();
    }

    #[TestWith(['client_credentials', 'application/json'])]
    #[TestWith(['client_credentials', 'text/html'])]
    #[TestWith(['authorization_code', 'application/json'])]
    #[TestWith(['authorization_code', 'text/html'])]
    public function test_the_token_endpoint_answers_server_error(string $grantType, string $accept): void
    {
        $client = $this->registerApp('app', clientCredentials: true);

        $this->post(route('lanyard.token'), [
            'grant_type' => $grantType,
            'code' => 'a-code',
            'redirect_uri' => $client->redirect_uris[0],
            'code_verifier' => self::VERIFIER,
            'client_id' => $client->id,
            'client_secret' => $this->secretOf('app'),
        ], ['Accept' => $accept])
            ->assertStatus(500)
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'error' => 'server_error',
                'error_description' => 'The authorization server encountered an unexpected condition which prevented it from fulfilling the request: there is no signing key yet',
            ]);

        Exceptions::assertReported(fn (NoCurrentSigningKey $exception) => str_contains($exception->getMessage(), 'php artisan lanyard:keys:rotate'));
    }

    /** @param  array<string, string>  $parameters */
    #[TestWith([[]])]
    #[TestWith([['prompt' => 'none']])]
    public function test_the_authorization_endpoint_shows_its_error_page(array $parameters): void
    {
        $client = $this->registerApp('app');

        $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ]))
            ->assertStatus(500)
            ->assertViewIs('lanyard::error')
            ->assertViewHas('reason', 'This site can\'t sign you in to apps yet: it has no signing key.')
            ->assertHeaderMissing('Location');

        Exceptions::assertReported(NoCurrentSigningKey::class);
    }

    public function test_the_endpoints_that_need_no_key_answer_as_they_always_do(): void
    {
        $this->host()->signIn(User::fixture());

        $this->get('/.well-known/openid-configuration')->assertOk();
        $this->get(route('lanyard.jwks'))->assertOk()->assertExactJson(['keys' => []]);
        $this->get(route('lanyard.userinfo'))->assertUnauthorized();
        $this->post(route('lanyard.introspect'), ['token' => 'a-token'])->assertUnauthorized();
        $this->post(route('lanyard.revoke'), ['token' => 'a-token'])->assertUnauthorized();
        $this->get(route('lanyard.logout'))->assertOk()->assertViewIs('lanyard::logout');

        Exceptions::assertNotReported(NoCurrentSigningKey::class);
    }
}
