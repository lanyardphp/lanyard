<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonInterval;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistration;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public clients (lanyard:client --public): no secret, PKCE with S256
 * always, no tokens of their own, and token requests limited per address
 * and client together, since anyone can name one.
 */
final class PublicClientsTest extends TestCase
{
    use RunsCommands;
    use SignsIn;

    private const string CALLBACK = 'https://native.example/callback';

    public function test_a_public_client_signs_in_with_pkce_and_no_secret(): void
    {
        $client = $this->registerPublicApp();
        $this->host()->signIn(User::fixture());

        $idToken = $this->redeemWithoutSecret($client, $this->codeFor($client))->assertOk()->json('id_token');

        $this->assertSame($client->id, $this->claim($idToken, 'azp'));
    }

    public function test_a_public_client_is_refused_without_pkce_or_with_the_plain_method(): void
    {
        $client = $this->registerPublicApp();
        $this->host()->signIn(User::fixture());

        // League refuses a public client's request without PKCE before it trusts the redirect URI.
        $this->get($this->authorizeUrl($client, ['code_challenge' => null, 'code_challenge_method' => null]))->assertBadRequest()->assertJson(['error' => 'invalid_request']);
        $this->assertSame('invalid_request', $this->authorize($client, ['code_challenge' => self::VERIFIER, 'code_challenge_method' => 'plain'])['error'] ?? null);
        $this->redeemWithoutSecret($client, $this->codeFor($client), ['code_verifier' => null])->assertBadRequest()->assertJson(['error' => 'invalid_request']);
    }

    public function test_a_loopback_redirect_matches_on_any_port_and_localhost_only_exactly(): void
    {
        $client = $this->registerPublicApp(['http://127.0.0.1/callback', 'http://[::1]/callback', 'http://localhost:8000/callback']);
        $this->host()->signIn(User::fixture());

        foreach (['http://127.0.0.1:51234/callback', 'http://[::1]:51234/callback', 'http://localhost:8000/callback'] as $redirect) {
            $this->assertArrayHasKey('code', $this->authorizeOnThisDevice($client, ['redirect_uri' => $redirect]), $redirect);
        }

        foreach (['http://127.0.0.1:51234/callback?extra=1', 'http://127.0.0.1:51234/other', 'http://localhost:51234/callback'] as $redirect) {
            $response = $this->get($this->authorizeUrl($client, ['redirect_uri' => $redirect]));

            $this->assertFalse($response->isRedirect(), "Redirected to {$redirect}");
            $this->assertSame('invalid_client', $response->json('error'));
        }
    }

    public function test_discovery_offers_public_clients_the_none_method(): void
    {
        $this->getJson(route('lanyard.discovery'))
            ->assertJson(['token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none']]);
    }

    public function test_a_public_client_is_registered_without_a_secret_and_never_let_off_pkce(): void
    {
        $client = $this->registerPublicApp();

        $this->assertSame([null, false, true, ['authorization_code']], [$client->secret, $client->confidential(), $client->require_pkce, $client->grant_types]);
    }

    /** @param  array<string, mixed>  $arguments */
    #[DataProvider('whatAPublicClientCantHave')]
    public function test_a_public_client_cant_have_what_needs_a_secret(array $arguments, string $key, string $message): void
    {
        try {
            app(ClientRegistrations::class)->make(...['name' => 'native', 'redirectUris' => [self::CALLBACK], 'public' => true, ...$arguments]);
            $this->fail("A public client was registered with {$key}.");
        } catch (ValidationException $refusal) {
            $this->assertSame([$key => [$message]], $refusal->errors());
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function whatAPublicClientCantHave(): iterable
    {
        yield 'a secret' => [['secret' => str_repeat('s', 48)], 'secret', 'A public client (public) has no secret (secret).'];
        yield 'an empty secret' => [['secret' => ''], 'secret', 'A public client (public) has no secret (secret).'];
        yield 'a previous secret kept' => [['keepPreviousSecretFor' => CarbonInterval::hour()], 'keep_previous_secret_for', 'A public client (public) has no previous secret to keep (keep_previous_secret_for).'];
        yield 'client credentials' => [['clientCredentials' => true], 'client_credentials', 'A public client (public) can\'t get tokens of its own (client_credentials).'];
        yield 'pkce optional' => [['pkceOptional' => true], 'pkce_optional', 'A public client (public) can\'t be let off PKCE (pkce_optional).'];
        yield 'a resource' => [['resources' => ['https://native.example/mcp']], 'resources', 'A public client (public) can\'t own a resource (resources): only a confidential client can ask who a token is for.'];
    }

    public function test_a_confidential_registration_built_by_hand_needs_a_secret(): void
    {
        $this->expectExceptionMessage('The secret field is required.');

        app(Clients::class)->register(new ClientRegistration(
            name: 'app',
            redirectUris: [self::CALLBACK],
            postLogoutRedirectUris: [],
            backchannelLogoutUri: null,
            scopes: ['openid'],
            clientCredentials: false,
            sector: null,
            pkceOptional: false,
            id: '0195f2a4-6b1e-7c3d-8e9f-a0b1c2d3e4f5',
            secret: null,
            keepPreviousSecretFor: null,
            access: null,
            requestable: null,
            minAcr: null,
            claimMap: null,
            initiateLoginUri: null,
        ));
    }

    public function test_a_client_registered_again_as_public_loses_its_secrets_and_gets_a_new_one_when_registered_confidential(): void
    {
        $register = fn (bool $public, ?string $secret = null, ?CarbonInterval $overlap = null) => app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'app', redirectUris: [self::CALLBACK], clientCredentials: ! $public, id: '0195f2a4-6b1e-7c3d-8e9f-a0b1c2d3e4f5', secret: $secret, keepPreviousSecretFor: $overlap, public: $public,
        ));
        $register(false, str_repeat('a', 48));
        $register(false, str_repeat('b', 48), CarbonInterval::hour());

        $client = $register(true);
        $this->assertSame([null, null, null], [$client->secret, $client->previous_secret, $client->previous_secret_expires_at]);
        $this->assertSame(['authorization_code'], $client->grant_types);

        $client = $register(false, str_repeat('c', 48), CarbonInterval::hour());
        $this->assertTrue($client->confidential());
        $this->assertNull($client->previous_secret);
        $this->post(route('lanyard.token'), ['grant_type' => 'client_credentials', 'client_id' => $client->id, 'client_secret' => str_repeat('c', 48)])->assertOk();
    }

    public function test_the_command_registers_a_public_client_and_shows_no_secret(): void
    {
        [$exitCode, $output] = $this->runCommand('lanyard:client', ['name' => 'native', '--redirect-uri' => [self::CALLBACK], '--public' => true]);

        $client = Client::query()->sole();
        $this->assertSame(0, $exitCode);
        $this->assertContains("OIDC_CLIENT_ID={$client->id}", $output);
        $this->assertContains('It is public: it has no secret, and signs people in with PKCE (S256).', $output);
        $this->assertEmpty(preg_grep('/OIDC_CLIENT_SECRET|copy it now/', $output));
        $this->assertNull($client->secret);
    }

    /** @param  array<string, mixed>  $options */
    #[DataProvider('optionsAPublicClientCantTake')]
    public function test_the_command_refuses_options_a_public_client_cant_take(array $options, string $message): void
    {
        [$exitCode, $output] = $this->runCommand('lanyard:client', ['name' => 'native', '--redirect-uri' => [self::CALLBACK], '--public' => true, ...$options]);

        $this->assertSame([1, ["ERROR  {$message}"]], [$exitCode, $output]);
        $this->assertSame(0, Client::query()->count());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function optionsAPublicClientCantTake(): iterable
    {
        yield '--secret' => [['--secret' => str_repeat('s', 48)], 'A public client (--public) has no secret (--secret).'];
        yield '--keep-previous-secret-for' => [['--keep-previous-secret-for' => '1 hour'], 'A public client (--public) has no previous secret to keep (--keep-previous-secret-for).'];
        yield '--client-credentials' => [['--client-credentials' => true], 'A public client (--public) can\'t get tokens of its own (--client-credentials).'];
        yield '--pkce-optional' => [['--pkce-optional' => true], 'A public client (--public) can\'t be let off PKCE (--pkce-optional).'];
        yield '--resource' => [['--resource' => ['https://native.example/mcp']], 'A public client (--public) can\'t own a resource (--resource): only a confidential client can ask who a token is for.'];
    }

    public function test_a_public_clients_token_requests_count_against_its_client_id_and_address_together(): void
    {
        config(['lanyard.rate_limits.token_per_minute' => 2]);
        $client = $this->registerPublicApp();
        $other = $this->registerPublicApp(name: 'other');

        $this->redeemWithoutSecret($client, 'not-a-code')->assertBadRequest();
        $this->redeemWithoutSecret($client, 'not-a-code')->assertBadRequest();
        $this->redeemWithoutSecret($client, 'not-a-code')->assertTooManyRequests()->assertHeader('Retry-After')->assertJson(['error' => 'invalid_request']);

        // Someone naming the client from elsewhere, or another client from here, has a limit of their own.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);
        $this->redeemWithoutSecret($client, 'not-a-code')->assertBadRequest();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->redeemWithoutSecret($other, 'not-a-code')->assertBadRequest();
    }

    public function test_a_public_clients_token_requests_never_count_as_failed_authentications(): void
    {
        config(['lanyard.rate_limits.failed_authentication_per_minute' => 1]);
        $client = $this->registerPublicApp();
        $app = $this->registerApp('app', clientCredentials: true);

        foreach (range(1, 3) as $request) {
            $this->redeemWithoutSecret($client, 'not-a-code')->assertBadRequest();
        }

        $wrong = ['grant_type' => 'client_credentials', 'client_id' => $app->id, 'client_secret' => 'wrong'];
        $this->post(route('lanyard.token'), $wrong)->assertUnauthorized();
        $this->post(route('lanyard.token'), $wrong)->assertTooManyRequests();
    }

    /** @param  list<string>  $redirectUris */
    private function registerPublicApp(array $redirectUris = [self::CALLBACK], string $name = 'native'): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: $name,
            redirectUris: $redirectUris,
            access: ClientAccess::Everyone,
            public: true,
        ));
    }

    /**
     * @param  array<string, string|null>  $overrides  null leaves a parameter out
     * @return array<array-key, mixed> the query the authorize endpoint redirected back with
     */
    private function authorize(Client $client, array $overrides = []): array
    {
        $location = (string) $this->get($this->authorizeUrl($client, $overrides))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * As authorize(), through the "Continue to <app>" page a first-party
     * public client with a loopback redirect always gets (assumed choice 41).
     *
     * @param  array<string, string|null>  $overrides  null leaves a parameter out
     * @return array<array-key, mixed> the query the authorize endpoint redirected back with
     */
    private function authorizeOnThisDevice(Client $client, array $overrides): array
    {
        $page = (string) $this->get($this->authorizeUrl($client, $overrides))->assertOk()->getContent();
        if (preg_match('/<form method="post" action="'.preg_quote(e(route('lanyard.consent')), '/').'"[^>]*>(.*?)<\/form>/s', $page, $form) !== 1) {
            $this->fail('The page has no form posting to the consent route.');
        }
        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $form[1], $inputs, PREG_SET_ORDER);
        $fields = collect($inputs)->mapWithKeys(fn (array $input) => [html_entity_decode($input[1]) => html_entity_decode($input[2], ENT_QUOTES | ENT_HTML5)])->all();

        $back = $this->post(route('lanyard.consent'), [...$fields, 'decision' => 'approve'])->assertStatus(303);
        $location = (string) $this->get((string) $back->headers->get('Location'))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }

    /** @param  array<string, string|null>  $overrides  null leaves a parameter out */
    private function authorizeUrl(Client $client, array $overrides = []): string
    {
        return route('lanyard.authorize', array_filter([
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            ...$overrides,
        ], fn (?string $value) => $value !== null));
    }

    /**
     * @param  array<string, string|null>  $overrides  null leaves a parameter out
     * @return TestResponse<Response>
     */
    private function redeemWithoutSecret(Client $client, string $code, array $overrides = []): TestResponse
    {
        return $this->post(route('lanyard.token'), array_filter([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $client->redirect_uris[0],
            'client_id' => $client->id,
            'code_verifier' => self::VERIFIER,
            ...$overrides,
        ], fn (?string $value) => $value !== null));
    }
}
