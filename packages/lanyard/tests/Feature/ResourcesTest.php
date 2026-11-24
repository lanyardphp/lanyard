<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Foundation\Application;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Consent\Consents;
use Lanyard\Models\AccessToken;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Symfony\Component\HttpFoundation\Response;

/**
 * Agents' tokens bound to a client's protected resource, with access to both
 * clients checked at authorize: how they are issued,
 * the IdP's own endpoints refusing such a token, and what a resource may be.
 * The directory's refusal is in lanyard/directory's AccessTest.
 */
final class ResourcesTest extends TestCase
{
    use RunsCommands;
    use SignsIn;

    private const string RESOURCE = 'https://app.example/mcp';

    private const string OTHER_RESOURCE = 'https://other.example/mcp';

    private Client $owner;

    private Client $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->registerApp('app');
        app(Resources::class)->set($this->owner, [self::RESOURCE]);
        $this->agent = $this->registerAgent('agent');
        $this->host()->signIn(User::fixture('Ada'));
    }

    public function test_an_agent_gets_a_token_bound_to_the_resource_without_openid(): void
    {
        $this->assertArrayNotHasKey('id_token', $this->redeemAt($this->agentCode(), ['resource' => self::RESOURCE])->assertOk()->json());
        $this->redeemAt($this->agentCode(), [])->assertOk();

        $this->assertSame([self::RESOURCE, self::RESOURCE], AccessToken::query()->pluck('resource')->all(), 'Named again or left out, it is the code\'s.');
        $this->assertSame([['mcp:use'], ['mcp:use']], AccessToken::query()->pluck('scopes')->all());
    }

    public function test_with_openid_it_gets_an_id_token_and_a_token_bound_to_the_resource(): void
    {
        $this->redeemAt($this->agentCode(['scope' => 'openid mcp:use']), [])->assertOk()->assertJsonStructure(['id_token']);

        $this->assertSame(self::RESOURCE, AccessToken::query()->sole()->resource);
    }

    public function test_an_unknown_resource_is_an_invalid_target(): void
    {
        $this->assertSame('invalid_target', $this->errorOf($this->authorize(['resource' => 'https://evil.example/mcp'])));
        $this->assertSame(0, AuthCode::query()->count());
    }

    public function test_two_resources_are_an_invalid_target_however_they_are_sent(): void
    {
        app(Resources::class)->set($this->registerApp('other'), [self::OTHER_RESOURCE]);
        $both = '&resource='.urlencode(self::RESOURCE).'&resource='.urlencode(self::OTHER_RESOURCE);

        $this->assertSame('invalid_target', $this->errorOf($this->get($this->authorizeUrl(['resource' => null]).$both)), 'Repeated, which PHP reads as the last.');
        $this->assertSame('invalid_target', $this->errorOf($this->authorize(['resource' => [self::RESOURCE, self::OTHER_RESOURCE]])), 'As an array.');

        $query = (string) parse_url($this->authorizeUrl(['resource' => null]).$both, PHP_URL_QUERY);
        parse_str($query, $parameters);
        $sentOn = (string) $this->call('POST', '/oidc/authorize', $parameters, server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: $query)
            ->assertStatus(303)->headers->get('Location');
        $this->assertSame('invalid_target', $this->errorOf($this->get($sentOn)), 'Repeated in a POST, sent on as the GET.');

        $this->assertSame(0, AuthCode::query()->count());
    }

    /**
     * The page, its answer and the way back read PHP's parsed query, the
     * code's resource the raw one: a request they read differently never
     * gets a page, a consent or a code.
     */
    public function test_a_resource_read_one_way_raw_and_another_parsed_is_an_invalid_target(): void
    {
        app(Resources::class)->set($this->registerApp('other'), [self::OTHER_RESOURCE]);
        app(Clients::class)->setFirstParty($this->agent, false);
        $one = '&resource='.urlencode(self::RESOURCE);
        $other = urlencode(self::OTHER_RESOURCE);

        foreach (["{$one}&+resource={$other}", "{$one}&%20resource={$other}", "{$one}&resource%00x={$other}", '&resource%5B%5D='.urlencode(self::RESOURCE), '&+resource%5B%5D='.urlencode(self::RESOURCE)] as $query) {
            $this->assertSame('invalid_target', $this->errorOf($this->get($this->authorizeUrl(['resource' => null]).$query)), $query);
        }

        $this->assertSame([], $this->remembered(self::RESOURCE));
        $this->assertSame([], $this->remembered(self::OTHER_RESOURCE));
        $this->assertSame(0, AuthCode::query()->count());
    }

    /**
     * resource[]= was left out of the page's form and its answer's key: an
     * approval of a page for one resource, its way back refused, waited in
     * the session and was taken for another sent the same way.
     */
    public function test_an_approval_isnt_taken_for_another_resource_sent_as_an_array(): void
    {
        app(Resources::class)->set($this->registerApp('other'), [self::OTHER_RESOURCE]);
        app(Clients::class)->setFirstParty($this->agent, false);
        $asArray = fn (string $resource) => $this->authorizeUrl(['resource' => null]).'&resource%5B%5D='.urlencode($resource);

        $first = $this->get($asArray(self::RESOURCE));

        // The answer that page's form would post, without the resource.
        parse_str((string) parse_url($this->authorizeUrl(['resource' => null]), PHP_URL_QUERY), $form);
        $this->post(route('lanyard.consent'), [...$form, 'decision' => 'approve'])->assertStatus(303);

        $this->assertSame('invalid_target', $this->errorOf($this->get($asArray(self::OTHER_RESOURCE))));
        $this->assertSame([], $this->remembered(self::OTHER_RESOURCE));
        $this->assertSame(0, AuthCode::query()->count());
        $this->assertSame('invalid_target', $this->errorOf($first), 'No page to approve either.');
    }

    /** Read the same raw and parsed, a lone resource PHP renames is the one the page names and the code is for. */
    public function test_a_lone_space_prefixed_resource_is_the_one_asked_and_bound(): void
    {
        app(Resources::class)->set($this->registerApp('other'), [self::OTHER_RESOURCE]);
        app(Clients::class)->setFirstParty($this->agent, false);

        $page = $this->get($this->authorizeUrl(['resource' => null]).'&+resource='.urlencode(self::OTHER_RESOURCE))->assertOk();

        $this->approveToCode($page, self::OTHER_RESOURCE);
    }

    /** A POST bounced to the GET goes on with PHP's reading, which the GET then reads the same both ways. */
    public function test_a_post_with_a_space_prefixed_resource_goes_on_as_one_resource(): void
    {
        app(Resources::class)->set($this->registerApp('other'), [self::OTHER_RESOURCE]);
        app(Clients::class)->setFirstParty($this->agent, false);

        $query = (string) parse_url($this->authorizeUrl(['resource' => null]), PHP_URL_QUERY).'&resource='.urlencode(self::RESOURCE).'&+resource='.urlencode(self::OTHER_RESOURCE);
        parse_str($query, $parameters);
        $sentOn = (string) $this->call('POST', '/oidc/authorize', $parameters, server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: $query)
            ->assertStatus(303)->headers->get('Location');
        parse_str((string) parse_url($sentOn, PHP_URL_QUERY), $sent);
        $this->assertSame(self::OTHER_RESOURCE, $sent['resource']);

        $this->approveToCode($this->get($sentOn)->assertOk(), self::OTHER_RESOURCE);
        $this->assertSame([], $this->remembered(self::RESOURCE));
    }

    /** A GET's JSON body never stands in for its query: the page carries the resource the code is for. */
    public function test_a_json_body_on_the_authorize_get_is_ignored(): void
    {
        app(Resources::class)->set($this->registerApp('other'), [self::OTHER_RESOURCE]);
        app(Clients::class)->setFirstParty($this->agent, false);

        $page = $this->call('GET', $this->authorizeUrl(), server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['resource' => self::OTHER_RESOURCE]))->assertOk();

        $this->approveToCode($page, self::RESOURCE);
        $this->assertSame([], $this->remembered(self::OTHER_RESOURCE));
    }

    public function test_a_scope_from_another_resource_is_an_invalid_target(): void
    {
        foreach (['mcp:use email', 'openid profile mcp:use', 'mcp:use groups'] as $scope) {
            $this->assertSame('invalid_target', $this->errorOf($this->authorize(['scope' => $scope])), $scope);
        }

        $this->assertSame('invalid_target', $this->errorOf($this->authorize(['scope' => 'openid mcp:use', 'resource' => null])), 'A resource\'s scope for this provider.');
        $this->assertSame(0, AuthCode::query()->count());
    }

    public function test_a_resource_needs_its_scope_and_a_client_registered_for_it(): void
    {
        $this->assertSame('invalid_scope', $this->errorOf($this->authorize(['scope' => 'openid'])));
        $this->assertSame('invalid_scope', $this->errorOf($this->authorize(['scope' => 'made-up'])), 'Unknown scopes are left out, so none is asked for.');
        $this->assertSame('invalid_scope', $this->errorOf($this->authorize(['client_id' => $this->registerApp('plain')->id, 'redirect_uri' => 'https://plain.example/callback'])));
    }

    public function test_the_token_request_names_the_codes_resource_or_none(): void
    {
        app(Resources::class)->set($this->registerApp('other'), [self::OTHER_RESOURCE]);

        $this->redeemAt($this->agentCode(), ['resource' => self::OTHER_RESOURCE])->assertBadRequest()->assertJson(['error' => 'invalid_target']);
        $this->redeemAt($this->agentCode(), ['resource' => 'https://evil.example/mcp'])->assertBadRequest()->assertJson(['error' => 'invalid_target']);
        $this->redeemAt($this->agentCode(['scope' => 'openid', 'resource' => null]), ['resource' => self::RESOURCE])->assertBadRequest()->assertJson(['error' => 'invalid_target']);

        $body = http_build_query($this->tokenRequest($this->agentCode(), [])).'&resource='.urlencode(self::OTHER_RESOURCE).'&resource='.urlencode(self::RESOURCE);
        parse_str($body, $parameters);
        $this->call('POST', route('lanyard.token'), $parameters, server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: $body)
            ->assertBadRequest()->assertJson(['error' => 'invalid_target']);

        $this->assertSame(0, AccessToken::query()->count());
    }

    public function test_a_token_bound_to_a_resource_is_refused_at_userinfo(): void
    {
        $token = (string) $this->redeemAt($this->agentCode(['scope' => 'openid mcp:use']), [])->assertOk()->json('access_token');

        $this->withToken($token)->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        $this->withToken($this->signInTo($this->owner)['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
    }

    public function test_the_person_needs_access_to_the_agents_client(): void
    {
        app(Assignments::class)->setAccess($this->agent, ClientAccess::Assigned, null);

        $this->authorize()->assertForbidden()->assertViewIs('lanyard::no-access')
            ->assertViewHas('parameters', fn (array $parameters) => $parameters['resource'] === self::RESOURCE);
        $this->assertSame(0, AuthCode::query()->count());
    }

    public function test_the_person_needs_access_to_the_resources_client(): void
    {
        app(Assignments::class)->setAccess($this->owner, ClientAccess::Assigned, null);

        $this->assertSame('access_denied', $this->errorOf($this->authorize()));
        $this->assertSame(0, AuthCode::query()->count());
    }

    public function test_a_clients_own_token_names_no_resource_and_gets_no_resource_scope(): void
    {
        $service = $this->registerAgent('service', clientCredentials: true);
        $clientCredentials = fn (array $parameters) => $this->post(route('lanyard.token'), [
            'grant_type' => 'client_credentials',
            'client_id' => $service->id,
            'client_secret' => $this->secretOf('service'),
            ...$parameters,
        ]);

        $clientCredentials(['resource' => self::RESOURCE])->assertBadRequest()->assertJson(['error' => 'invalid_target']);
        $this->assertSame(0, AccessToken::query()->count());

        $clientCredentials(['scope' => 'mcp:use'])->assertOk();
        $this->assertSame([], AccessToken::query()->sole()->scopes);
    }

    public function test_a_resource_is_an_https_url_without_a_fragment_matched_exactly(): void
    {
        foreach (['http://app.example/mcp', 'https://app.example/mcp#tools', 'https://user:pass@app.example/mcp', 'not a url', ''] as $refused) {
            $this->assertRefused(fn () => app(Resources::class)->set($this->owner, [$refused]), 'A resource (resources) is an https URL of up to 255 characters without a user name, password or fragment, matched exactly: "'.$refused.'" isn\'t one.');
        }

        $this->assertSame([self::RESOURCE], app(Resources::class)->of($this->owner));
        $this->assertSame('invalid_target', $this->errorOf($this->authorize(['resource' => 'https://APP.example/mcp'])));
        $this->assertSame('invalid_target', $this->errorOf($this->authorize(['resource' => self::RESOURCE.'/'])));
    }

    public function test_a_public_client_owns_no_resource_and_another_clients_is_taken(): void
    {
        $public = $this->registerApp('public');
        $public->forceFill(['secret' => null])->save();

        $this->assertRefused(fn () => app(Resources::class)->set($public, [self::OTHER_RESOURCE]), 'A public client can\'t own a resource (resources): only a confidential client can ask who a token is for.');
        $this->assertRefused(fn () => app(Resources::class)->set($this->agent, [self::RESOURCE]), self::RESOURCE.' is another client\'s resource (resources).');

        app(Resources::class)->set($public, []);
        $this->assertSame([], app(Resources::class)->of($public));
    }

    /**
     * A resource its client stops owning takes what was bound to it: codes,
     * tokens, chains whole, and what people allowed agents there. Giving the
     * URI to another client, or back to this one, revives none of it.
     */
    public function test_a_resource_its_client_stops_owning_takes_its_codes_tokens_and_consents(): void
    {
        app(Resources::class)->set($this->owner, [self::RESOURCE, self::OTHER_RESOURCE]);
        app(Clients::class)->setRefreshTokens($this->agent, true);
        $userId = (string) User::query()->value('id');
        $tokens = $this->redeemAt($this->agentCode(), [])->assertOk()->json();
        $code = $this->agentCode();
        $kept = $this->redeemAt($this->agentCode(['resource' => self::OTHER_RESOURCE]), [])->assertOk()->json();
        app(Consents::class)->remember($userId, $this->agent, self::RESOURCE, ['mcp:use']);
        app(Consents::class)->remember($userId, $this->agent, self::OTHER_RESOURCE, ['mcp:use']);

        app(Resources::class)->set($this->owner, [self::OTHER_RESOURCE]);
        app(Resources::class)->set($this->registerApp('newowner'), [self::RESOURCE]);

        $this->assertSame([], AccessToken::query()->where('resource', self::RESOURCE)->where('revoked', false)->pluck('id')->all());
        $this->assertSame([], RefreshToken::query()->where('resource', self::RESOURCE)->where('revoked', false)->pluck('id')->all());
        $this->assertTrue(AuthCode::query()->where('resource', self::RESOURCE)->get()->every->revoked);
        $this->redeemAt($code, [])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->refresh($tokens['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->assertSame([], app(Consents::class)->remembered($userId, $this->agent, self::RESOURCE));

        $this->refresh($kept['refresh_token'])->assertOk();
        $this->assertSame(['mcp:use'], app(Consents::class)->remembered($userId, $this->agent, self::OTHER_RESOURCE));
    }

    public function test_a_registration_sets_its_resources_or_keeps_them(): void
    {
        $this->registerOwnerWith(null);
        $this->assertSame([self::RESOURCE], app(Resources::class)->of($this->owner), 'Left out, they stay.');

        $this->registerOwnerWith([self::OTHER_RESOURCE, self::RESOURCE]);
        $this->assertSame([self::RESOURCE, self::OTHER_RESOURCE], app(Resources::class)->of($this->owner));

        $this->registerOwnerWith([]);
        $this->assertSame([], app(Resources::class)->of($this->owner));

        $this->assertRefused(fn () => $this->registerOwnerWith(['http://app.example/mcp']), 'A resource (resources) is an https URL of up to 255 characters without a user name, password or fragment, matched exactly: "http://app.example/mcp" isn\'t one.', 'resources.0');
    }

    public function test_a_client_registered_again_as_public_gives_up_its_resources_and_the_tokens_bound_to_them(): void
    {
        $this->redeemAt($this->agentCode(), [])->assertOk();

        app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback'], id: $this->owner->id, public: true));

        $this->assertSame([], app(Resources::class)->of($this->owner));
        $this->assertSame([], AccessToken::query()->where('resource', self::RESOURCE)->where('revoked', false)->pluck('id')->all());
    }

    public function test_the_commands_set_and_clear_a_clients_resources(): void
    {
        $owns = 'Agents may ask for tokens bound to '.self::RESOURCE.', '.self::OTHER_RESOURCE.' (scope mcp:use); only "app" gets to know who each is for.';

        [$exitCode, $lines] = $this->runCommand('lanyard:client-settings', ['client-id' => $this->owner->id, '--resource' => [self::RESOURCE, self::OTHER_RESOURCE]]);
        $this->assertSame([0, $owns], [$exitCode, $lines[1]]);

        [$exitCode, $lines] = $this->runCommand('lanyard:client-settings', ['client-id' => $this->owner->id, '--resource' => ['none']]);
        $this->assertSame([0, '"app" owns no resources.'], [$exitCode, $lines[1]]);

        $this->assertSame([1, ['ERROR  A resource (--resource) is an https URL of up to 255 characters without a user name, password or fragment, matched exactly: "http://app.example/mcp" isn\'t one.']],
            $this->runCommand('lanyard:client-settings', ['client-id' => $this->owner->id, '--resource' => ['http://app.example/mcp']]));

        [$exitCode, $lines] = $this->runCommand('lanyard:client', ['name' => 'app', '--id' => $this->owner->id, '--secret' => $this->secretOf('app'), '--redirect-uri' => ['https://app.example/callback'], '--resource' => [self::RESOURCE, self::OTHER_RESOURCE]]);
        $this->assertSame(0, $exitCode);
        $this->assertContains($owns, $lines);
        $this->assertSame([self::RESOURCE, self::OTHER_RESOURCE], app(Resources::class)->of($this->owner));

        $this->assertSame([1, ['ERROR  '.self::RESOURCE.' is another client\'s resource (--resource).']],
            $this->runCommand('lanyard:client', ['name' => 'agent', '--id' => $this->agent->id, '--secret' => $this->secretOf('agent'), '--redirect-uri' => ['https://agent.example/callback'], '--resource' => [self::RESOURCE]]));
    }

    public function test_discovery_offers_the_resource_scope_and_is_oauth_metadata_too(): void
    {
        $discovery = $this->getJson('/.well-known/openid-configuration')->assertOk();

        $this->assertContains('mcp:use', $discovery->json('scopes_supported'));
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->assertExactJson($discovery->json());
    }

    /** RFC 8414 section 3: the well-known segment goes between the host and the issuer's path, unlike OIDC Discovery's. */
    #[DefineEnvironment('atAnIssuerWithAPath')]
    public function test_for_an_issuer_with_a_path_the_oauth_metadata_puts_the_path_after_the_segment(): void
    {
        $discovery = $this->getJson('/tenant/.well-known/openid-configuration')->assertOk();

        $this->assertSame('https://idp.example/tenant', $discovery->json('issuer'));
        $this->getJson('/.well-known/oauth-authorization-server/tenant')->assertOk()->assertExactJson($discovery->json());
        $this->getJson('/tenant/.well-known/oauth-authorization-server')->assertNotFound();
        $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
    }

    protected function atAnIssuerWithAPath(Application $app): void
    {
        $app['config']->set('lanyard.issuer', 'https://idp.example/tenant');
    }

    /** @param  list<string>|null  $resources */
    private function registerOwnerWith(?array $resources): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'app',
            redirectUris: ['https://app.example/callback'],
            id: $this->owner->id,
            secret: $this->secretOf('app'),
            resources: $resources,
        ));
    }

    private function registerAgent(string $name, bool $clientCredentials = false): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: $name,
            redirectUris: ["https://{$name}.example/callback"],
            scopes: ['openid', 'mcp:use'],
            clientCredentials: $clientCredentials,
            secret: $this->secretOf($name),
            access: ClientAccess::Everyone,
        ));
    }

    /** @param  array<string, string|list<string>|null>  $parameters  the agent's authorize request's, changed; null leaves one out */
    private function authorizeUrl(array $parameters = []): string
    {
        return route('lanyard.authorize', array_filter([
            'response_type' => 'code',
            'client_id' => $this->agent->id,
            'redirect_uri' => $this->agent->redirect_uris[0],
            'scope' => 'mcp:use',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            'resource' => self::RESOURCE,
            ...$parameters,
        ], fn (mixed $value) => $value !== null));
    }

    /**
     * @param  array<string, string|list<string>|null>  $parameters
     * @return TestResponse<Response>
     */
    private function authorize(array $parameters = []): TestResponse
    {
        return $this->get($this->authorizeUrl($parameters));
    }

    /** @param  array<string, string|list<string>|null>  $parameters */
    private function agentCode(array $parameters = []): string
    {
        $query = $this->redirectQuery($this->authorize($parameters));
        $this->assertArrayHasKey('code', $query);

        return (string) $query['code'];
    }

    /**
     * The agent redeems the code, with these parameters besides.
     *
     * @param  array<string, string>  $parameters
     * @return TestResponse<Response>
     */
    private function redeemAt(string $code, array $parameters): TestResponse
    {
        return $this->post(route('lanyard.token'), $this->tokenRequest($code, $parameters));
    }

    /** @return TestResponse<Response> */
    private function refresh(string $refreshToken): TestResponse
    {
        return $this->post(route('lanyard.token'), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $this->agent->id,
            'client_secret' => $this->secretOf('agent'),
        ]);
    }

    /**
     * @param  array<string, string>  $parameters
     * @return array<string, string>
     */
    private function tokenRequest(string $code, array $parameters): array
    {
        return [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->agent->redirect_uris[0],
            'client_id' => $this->agent->id,
            'client_secret' => $this->secretOf('agent'),
            'code_verifier' => self::VERIFIER,
            ...$parameters,
        ];
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<int|string, mixed>
     */
    private function redirectQuery(TestResponse $response): array
    {
        $location = (string) $response->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }

    /** @param  TestResponse<Response>  $response */
    private function errorOf(TestResponse $response): mixed
    {
        $query = $this->redirectQuery($response);
        $this->assertMatchesRegularExpression('#^https://[a-z]+\.example/callback\?#', (string) $response->headers->get('Location'), 'Sent to the client, not shown here.');

        return $query['error'] ?? null;
    }

    /**
     * The consent page names the resource's app and carries the resource;
     * approving it remembers the consent and issues the code for it alone.
     *
     * @param  TestResponse<Response>  $page
     */
    private function approveToCode(TestResponse $page, string $resource): void
    {
        $owner = (string) app(Resources::class)->owner($resource)?->name;
        $page->assertViewIs('lanyard::consent')->assertSeeText("agent wants to use {$owner} for you.");
        $form = $page->viewData('parameters');
        $this->assertSame($resource, $form['resource'] ?? null);

        $back = (string) $this->post(route('lanyard.consent'), [...$form, 'decision' => 'approve'])->assertStatus(303)->headers->get('Location');
        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($back)));
        $this->assertSame($resource, AuthCode::query()->sole()->resource);
        $this->assertSame(['mcp:use'], $this->remembered($resource));
    }

    /** @return list<string> the scopes Ada allowed the agent for this resource */
    private function remembered(string $resource): array
    {
        return app(Consents::class)->remembered((string) User::query()->value('id'), $this->agent, $resource);
    }

    private function assertRefused(callable $refused, string $message, string $key = 'resources'): void
    {
        try {
            $refused();
            $this->fail("Taken: {$message}");
        } catch (ValidationException $exception) {
            $this->assertSame([$key => [$message]], $exception->errors());
        }
    }
}
