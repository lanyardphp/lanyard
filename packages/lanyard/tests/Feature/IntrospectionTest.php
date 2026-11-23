<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Consent\Consents;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use League\OAuth2\Server\CryptTrait;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST {prefix}/introspect (handoff 4, assumed choice 43, and choice 39 at
 * introspection): only the client that owns the token's resource learns who
 * it's for, in its own sector, while the person may use both clients.
 */
final class IntrospectionTest extends TestCase
{
    use SignsIn;

    private const string RESOURCE = 'https://app.example/mcp';

    private Client $owner;

    private Client $agent;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->owner = $this->registerApp('app', clientCredentials: true);
        app(Resources::class)->set($this->owner, [self::RESOURCE]);
        $this->agent = app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'agent',
            redirectUris: ['https://agent.example/callback'],
            scopes: ['openid', 'mcp:use'],
            secret: $this->secretOf('agent'),
            access: ClientAccess::Everyone,
        ));
        $this->ada = User::fixture('Ada');
        $this->host()->signIn($this->ada);
    }

    public function test_the_resources_owner_learns_who_the_token_is_for_in_its_own_sector(): void
    {
        $tokens = $this->agentTokens('openid mcp:use');
        $agentSub = $this->claim($tokens->json('id_token'), 'sub');
        $token = (string) $tokens->json('access_token');
        $ownSub = $this->claim($this->redeem($this->owner, $this->codeFor($this->owner))->json('id_token'), 'sub');

        $this->introspect($token)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([
            'active' => true,
            'iss' => 'https://idp.example',
            'sub' => $ownSub,
            'aud' => self::RESOURCE,
            'client_id' => $this->agent->id,
            'scope' => 'openid mcp:use',
            'iat' => now()->getTimestamp(),
            'exp' => now()->addHour()->getTimestamp(),
        ]);
        $this->assertNotSame($agentSub, $ownSub, 'The agent knows the person by another sub.');

        $this->introspect($token, ['token_type_hint' => 'refresh_token'])->assertJson(['active' => true]);
        $this->withBasicAuth($this->owner->id, $this->secretOf('app'))->post(route('lanyard.introspect'), ['token' => $token])->assertJson(['active' => true]);
        // Basic and the form body at once is two ways (ClientAuthentication, RFC 6749 2.3).
        $this->post(route('lanyard.introspect'), ['token' => $token, ...$this->credentials($this->owner)])->assertUnauthorized()->assertJson(['error' => 'invalid_client']);
        $this->flushHeaders();
        $this->post(route('lanyard.introspect', ['token' => $token]), $this->credentials($this->owner))->assertExactJson(['active' => false]);
    }

    public function test_any_other_client_learns_nothing(): void
    {
        $token = $this->agentToken();
        $other = $this->registerApp('other');

        $this->introspect($token, client: $this->agent)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['active' => false]);
        $this->introspect($token, client: $other)->assertExactJson(['active' => false]);
    }

    public function test_only_a_confidential_client_may_ask(): void
    {
        $token = $this->agentToken();
        $public = $this->registerApp('public');
        $public->forceFill(['secret' => null])->save();
        $refused = fn (TestResponse $response) => $response->assertUnauthorized()->assertJson(['error' => 'invalid_client'])
            ->assertHeader('WWW-Authenticate', 'Basic realm="OAuth"')->assertHeader('Cache-Control', 'no-store, private');

        $refused($this->post(route('lanyard.introspect'), ['token' => $token, 'client_id' => $public->id]));
        $refused($this->post(route('lanyard.introspect'), ['token' => $token, 'client_id' => $public->id, 'client_secret' => $this->secretOf('public')]));
        $refused($this->withBasicAuth($public->id, '')->post(route('lanyard.introspect'), ['token' => $token]));
        $refused($this->post(route('lanyard.introspect'), ['token' => $token]));
        $refused($this->introspect($token, ['client_secret' => 'wrong']));

        // Made public while its last secret still works.
        $public->forceFill(['previous_secret' => app(Hasher::class)->make($this->secretOf('public')), 'previous_secret_expires_at' => now()->addHour()])->save();
        $refused($this->post(route('lanyard.introspect'), ['token' => $token, 'client_id' => $public->id, 'client_secret' => $this->secretOf('public')]));
    }

    public function test_a_revoked_or_expired_token_is_inactive(): void
    {
        $revoked = $this->agentToken();
        AccessToken::query()->update(['revoked' => true]);
        $this->introspect($revoked)->assertExactJson(['active' => false]);

        $token = $this->agentToken();
        $this->travel(3599)->seconds();
        $this->introspect($token)->assertJson(['active' => true]);
        $this->travel(1)->second();
        $this->introspect($token)->assertExactJson(['active' => false]);
    }

    public function test_tokens_for_this_provider_and_a_clients_own_are_inactive(): void
    {
        $this->introspect($this->signInTo($this->owner)['access_token'])->assertExactJson(['active' => false]);

        $own = $this->post(route('lanyard.token'), ['grant_type' => 'client_credentials', ...$this->credentials($this->owner)])->assertOk()->json('access_token');
        $this->introspect((string) $own)->assertExactJson(['active' => false]);

        // Even bound to a resource, which the token endpoint never does.
        AccessToken::query()->whereNull('user_id')->update(['resource' => self::RESOURCE]);
        $this->introspect((string) $own)->assertExactJson(['active' => false]);
    }

    /**
     * League's format until A2 brings Lanyard's (I1 tests it again then):
     * whatever a refresh token looks like, it isn't an access token.
     */
    public function test_a_refresh_token_is_inactive(): void
    {
        $accessToken = AccessToken::query()->findOrFail((string) explode('.', $this->agentToken())[0]);
        $refreshToken = (new RefreshToken)->forceFill([
            'id' => bin2hex(random_bytes(40)),
            'access_token_id' => $accessToken->id,
            'idp_session_id' => $accessToken->idp_session_id,
            'resource' => self::RESOURCE,
            'revoked' => false,
            'expires_at' => now()->addDays(14),
        ]);
        $refreshToken->save();
        $league = new class
        {
            use CryptTrait;

            public function render(string $payload): string
            {
                $this->setEncryptionKey(bin2hex(random_bytes(32)));

                return $this->encrypt($payload);
            }
        };
        $encrypted = $league->render((string) json_encode(['client_id' => $this->agent->id, 'refresh_token_id' => $refreshToken->id, 'access_token_id' => $accessToken->id, 'scopes' => ['mcp:use'], 'user_id' => $this->ada->getKey(), 'expire_time' => now()->addDays(14)->getTimestamp()]));

        foreach ([$encrypted, $refreshToken->id] as $token) {
            $this->introspect($token, ['token_type_hint' => 'refresh_token'])->assertExactJson(['active' => false]);
        }
    }

    /** Lanyard's own refresh tokens (A2): inactive, and the access token a refresh gives is still bound to the resource. */
    public function test_a_refresh_token_in_lanyards_format_is_inactive(): void
    {
        app(Clients::class)->setRefreshTokens($this->agent, true);
        $refreshToken = (string) $this->agentTokens()->json('refresh_token');

        $this->introspect($refreshToken)->assertExactJson(['active' => false]);
        $this->introspect($refreshToken, ['token_type_hint' => 'refresh_token'])->assertExactJson(['active' => false]);

        $refreshed = $this->post(route('lanyard.token'), ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, ...$this->credentials($this->agent)])->assertOk();
        $this->introspect((string) $refreshed->json('refresh_token'))->assertExactJson(['active' => false]);
        $this->introspect((string) $refreshed->json('access_token'))->assertJson(['active' => true, 'aud' => self::RESOURCE]);
    }

    /** A client registered public (lanyard:client --public) authenticates by client_id alone elsewhere; not here. */
    public function test_a_client_registered_public_is_refused(): void
    {
        $public = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'native', redirectUris: ['http://127.0.0.1/callback'], public: true));

        $this->post(route('lanyard.introspect'), ['token' => $this->agentToken(), 'client_id' => $public->id])
            ->assertUnauthorized()->assertJson(['error' => 'invalid_client'])->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_losing_access_at_either_client_makes_the_token_inactive_before_anything_revokes_it(): void
    {
        foreach (['agent' => $this->agent, 'owner' => $this->owner] as $which => $client) {
            app(Assignments::class)->setAccess($client, ClientAccess::Assigned, null);
            app(Assignments::class)->assignPerson($client, $this->ada->email, '+10 minutes', null);
            $token = $this->agentToken();
            $this->introspect($token)->assertJson(['active' => true]);

            $this->travel(10)->minutes();

            $this->assertSame(['active' => false], $this->introspect($token)->json(), "No access at the {$which}'s client.");
            $this->assertFalse(AccessToken::query()->findOrFail(explode('.', $token)[0])->revoked, 'Introspection asks; the sweep hasn\'t run.');
            app(Assignments::class)->setAccess($client, ClientAccess::Everyone, null);
        }
    }

    /**
     * The token was issued against a document that checked out: asking who
     * it is for reads the agent's stored row, never its host, which may be
     * down. The feature switched off or the host no longer allowed still
     * refuses at once.
     */
    public function test_an_agent_known_by_its_metadata_document_is_judged_by_its_stored_row_not_its_host(): void
    {
        config(['lanyard.client_metadata_documents.enabled' => true, 'lanyard.client_metadata_documents.allowed_hosts' => ['agent.example']]);
        Http::fake(['agent.example/*' => Http::response(status: 503)]);
        $agent = Client::query()->forceCreate([
            'id' => 'https://agent.example/oauth/client.json',
            'name' => 'agent.example',
            'secret' => null,
            'redirect_uris' => ['https://agent.example/callback'],
            'post_logout_redirect_uris' => [],
            'grant_types' => ['authorization_code'],
            'scopes' => ['openid', 'mcp:use'],
            'access' => ClientAccess::Everyone,
            'first_party' => false,
            'metadata_document' => true,
            'metadata_document_expires_at' => now()->addMinutes(5),
        ]);
        app(Consents::class)->remember((string) $this->ada->getKey(), $agent, self::RESOURCE, ['mcp:use']);
        $token = (string) $this->agentTokens(agent: $agent)->json('access_token');

        $this->travel(5)->minutes();

        $this->introspect($token)->assertJson(['active' => true, 'client_id' => $agent->id]);
        Http::assertNothingSent();
        config(['lanyard.client_metadata_documents.allowed_hosts' => []]);
        $this->introspect($token)->assertExactJson(['active' => false]);
        config(['lanyard.client_metadata_documents.enabled' => false, 'lanyard.client_metadata_documents.allowed_hosts' => ['agent.example']]);
        $this->introspect($token)->assertExactJson(['active' => false]);
    }

    public function test_introspection_is_limited_per_client_and_failures_per_address(): void
    {
        config(['lanyard.rate_limits.introspection_per_minute' => 2, 'lanyard.rate_limits.failed_authentication_per_minute' => 2]);
        $token = $this->agentToken();

        $this->introspect($token, ['client_secret' => 'wrong'])->assertUnauthorized();
        $this->introspect($token, ['client_secret' => 'wrong'])->assertUnauthorized();
        $this->introspect($token, ['client_secret' => 'wrong'])->assertTooManyRequests()->assertHeader('Retry-After')->assertHeader('Cache-Control', 'no-store, private')->assertJson(['error' => 'invalid_request']);

        $this->introspect($token)->assertJson(['active' => true]);
        $this->introspect($token)->assertJson(['active' => true]);
        $this->introspect($token)->assertTooManyRequests()->assertHeader('Retry-After', '60')->assertHeader('Cache-Control', 'no-store, private');
        $this->introspect($token, client: $this->registerApp('other'))->assertOk();

        $this->travel(60)->seconds();
        $this->introspect($token)->assertJson(['active' => true]);
    }

    /**
     * Anyone can send junk to an app's resource, which the app has to ask
     * about: a token that isn't a live one of ours counts against a limit
     * of its own, so it can't use up the one real tokens need.
     */
    public function test_unknown_tokens_count_against_a_limit_of_their_own(): void
    {
        config(['lanyard.rate_limits.introspection_per_minute' => 2]);
        $token = $this->agentToken();

        $this->introspect('junk-1')->assertExactJson(['active' => false]);
        $this->introspect('junk-2')->assertExactJson(['active' => false]);
        $this->introspect('junk-3')->assertTooManyRequests()->assertHeader('Retry-After', '60')->assertHeader('Cache-Control', 'no-store, private');

        $this->introspect($token)->assertJson(['active' => true]);
        $this->introspect($token)->assertJson(['active' => true]);
        $this->introspect('junk-4')->assertTooManyRequests();
        $this->introspect($token)->assertTooManyRequests();
    }

    public function test_discovery_names_the_endpoint_for_confidential_clients_only(): void
    {
        $this->getJson('/.well-known/openid-configuration')->assertJson([
            'introspection_endpoint' => 'https://idp.example/oidc/introspect',
            'introspection_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
        ]);
    }

    /** @return TestResponse<Response> the agent's token response for Ada, bound to the resource */
    private function agentTokens(string $scope = 'mcp:use', ?Client $agent = null): TestResponse
    {
        $agent ??= $this->agent;
        $location = (string) $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $agent->id,
            'redirect_uri' => $agent->redirect_uris[0],
            'scope' => $scope,
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            'resource' => self::RESOURCE,
        ]))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $code = $query['code'] ?? '';

        $code = is_string($code) ? $code : '';

        return ($agent->confidential() ? $this->redeem($agent, $code) : $this->post(route('lanyard.token'), [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $agent->redirect_uris[0],
            'client_id' => $agent->id,
            'code_verifier' => self::VERIFIER,
        ]))->assertOk();
    }

    private function agentToken(): string
    {
        return (string) $this->agentTokens()->json('access_token');
    }

    /**
     * The client introspects the token, owner by default, with these form parameters besides.
     *
     * @param  array<string, string>  $parameters
     * @return TestResponse<Response>
     */
    private function introspect(string $token, array $parameters = [], ?Client $client = null): TestResponse
    {
        return $this->post(route('lanyard.introspect'), ['token' => $token, ...$this->credentials($client ?? $this->owner), ...$parameters]);
    }

    /** @return array{client_id: string, client_secret: string} */
    private function credentials(Client $client): array
    {
        return ['client_id' => $client->id, 'client_secret' => $this->secretOf($client->name)];
    }
}
