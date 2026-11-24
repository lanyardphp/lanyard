<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use Lanyard\Access\ClientAccess;
use Lanyard\Agents\YourAgent;
use Lanyard\Agents\YourAgents;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Consent\Consents;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\Testing\FakeHost;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Your agents: the clients a person allowed
 * or that hold a live token of theirs bound to an app's resource, and
 * POST {prefix}/agents/revoke, which takes back what they allowed one of
 * them, for the signed-in person alone, answering for anyone else's client
 * as for an unknown one. The starter's YourAgentsTest has the CSRF check
 * and the page. Revoking the tokens too is AgentTokensTest's.
 */
final class YourAgentsTest extends TestCase
{
    use SignsIn;

    private const string RESOURCE = 'https://wiki.example/mcp';

    private const string REFUSED = 'There is no agent of yours with that ID (client_id).';

    private Client $wiki;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00'));
        $this->wiki = $this->registerApp('wiki');
        app(Resources::class)->set($this->wiki, [self::RESOURCE]);
        $this->ada = User::fixture('Ada');
        $this->host()->signIn($this->ada);
    }

    public function test_the_list_holds_each_client_allowed_or_holding_a_live_resource_bound_token_by_name(): void
    {
        $desk = $this->thirdParty('desk');
        $agent = $this->metadataDocumentClient();
        $bot = $this->registerApp('bot');

        $this->travelTo(CarbonImmutable::parse('2026-11-23 09:00:00'));
        $this->allow($desk, null, ['openid', 'profile']);
        $this->allow($agent, self::RESOURCE, ['mcp:use']);
        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00'));
        $this->token($agent, self::RESOURCE, ['openid', 'mcp:use'], createdAt: '2026-11-23 09:30:00');
        $this->token($bot, self::RESOURCE, ['mcp:use'], createdAt: '2026-11-23 09:45:00');

        // None of these is one of Ada's agents.
        $this->token($this->registerApp('gone'), self::RESOURCE, ['mcp:use'], revoked: true);
        $this->token($this->registerApp('late'), self::RESOURCE, ['mcp:use'], expiresAt: '2026-11-23 10:00:00');
        $this->token($this->registerApp('app'), null, ['openid']);
        $this->allow($this->thirdParty('other'), null, ['openid'], User::fixture('Bob'));
        $retired = $this->thirdParty('retired');
        $this->allow($retired, null, ['openid']);
        $retired->forceFill(['revoked' => true])->save();

        $this->assertEquals([
            new YourAgent($agent->id, 'agent', 'agent.example', ['wiki'], ['mcp:use', 'openid'], CarbonImmutable::parse('2026-11-23 09:00:00'), CarbonImmutable::parse('2026-11-23 09:30:00')),
            new YourAgent($bot->id, 'bot', null, ['wiki'], ['mcp:use'], null, CarbonImmutable::parse('2026-11-23 09:45:00')),
            new YourAgent($desk->id, 'desk', null, [], ['openid', 'profile'], CarbonImmutable::parse('2026-11-23 09:00:00'), null),
        ], $this->agents());
    }

    /** An expiry the sweep hasn't reached yet already takes a token-only agent off the list. */
    public function test_a_token_only_agent_leaves_the_list_as_its_token_expires(): void
    {
        $bot = $this->registerApp('bot');
        $this->token($bot, self::RESOURCE, ['mcp:use'], expiresAt: '2026-11-23 11:00:00');

        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:59:59'));
        $this->assertSame([$bot->id], array_column($this->agents(), 'clientId'));

        $this->travelTo(CarbonImmutable::parse('2026-11-23 11:00:00'));
        $this->assertSame([], $this->agents());
    }

    /** A resource no client owns any more is named by its URI. */
    public function test_an_app_is_named_by_its_owner_while_the_resource_has_one(): void
    {
        $agent = $this->thirdParty('agent');
        $this->allow($agent, self::RESOURCE, ['mcp:use']);

        $this->assertSame(['wiki'], $this->agents()[0]->apps);

        $this->wiki->forceFill(['revoked' => true])->save();
        $this->assertSame([self::RESOURCE], $this->agents()[0]->apps);
    }

    public function test_withdrawing_takes_back_all_the_person_allowed_that_client_alone_and_goes_back_to_the_hosts_page(): void
    {
        $agent = $this->metadataDocumentClient();
        $desk = $this->thirdParty('desk');
        $bob = User::fixture('Bob');
        $this->allow($agent, self::RESOURCE, ['mcp:use']);
        $this->allow($agent, null, ['openid']);
        $this->allow($agent, self::RESOURCE, ['mcp:use'], $bob);
        $this->allow($desk, null, ['openid']);

        $answer = $this->answer($this->withHeader('Referer', 'https://evil.example/')->revoke([
            'client_id' => $agent->id,
            'redirect_to' => 'https://evil.example/',
            '_previous' => ['url' => 'https://evil.example/'],
        ]));

        $this->assertSame([303, url('/agents'), null], $answer);
        $this->assertSame([$desk->id], array_column($this->agents(), 'clientId'));
        $this->assertSame([], app(Consents::class)->remembered($this->userId(), $agent, self::RESOURCE));
        $this->assertSame([], app(Consents::class)->remembered($this->userId(), $agent, null));
        $this->assertSame(['mcp:use'], app(Consents::class)->remembered((string) $bob->getKey(), $agent, self::RESOURCE));
    }

    /**
     * Withdrawing signs the person out of that client alone, as a removal
     * does: its row in the IdP session names the event and it gets a logout
     * token, while the IdP session and the person's tokens other clients
     * hold for its resources go on.
     */
    public function test_withdrawing_signs_the_person_out_of_that_client_and_leaves_tokens_for_its_resources_alone(): void
    {
        Http::fake(['*' => Http::response()]);
        $this->allow($this->wiki, null, ['openid']);
        $sid = $this->signInTo($this->wiki)['sid'];
        $this->token($this->metadataDocumentClient(), self::RESOURCE, ['mcp:use']);

        app(YourAgents::class)->withdraw($this->userId(), $this->wiki->id);

        $this->assertSame([$sid], $this->logoutTokenSids($this->wiki));
        $this->assertSame([SecurityEvents::CONSENT_WITHDRAWN], DB::table('lanyard_security_events')->pluck('type')->all());
        $this->assertSame(0, DB::table('lanyard_sessions')->whereNotNull('ended_at')->count(), 'The IdP session goes on.');
        $this->assertSame(1, AccessToken::query()->where(['client_id' => 'https://agent.example/oauth/client.json', 'revoked' => false])->count());
    }

    /**
     * Unknown (a URL too, while metadata documents are on: nothing is
     * fetched), another person's, one with only a dead token, a revoked one,
     * named outside the form body or not as text: every answer is the
     * unknown client's, and nothing is withdrawn.
     */
    public function test_a_client_that_isnt_theirs_gets_the_same_answer_as_an_unknown_one(): void
    {
        config(['lanyard.client_metadata_documents.enabled' => true, 'lanyard.client_metadata_documents.allowed_hosts' => ['nobody.example'], 'lanyard.agents_path' => '/me/agents']);
        $unknown = $this->answer($this->revoke(['client_id' => 'https://nobody.example/client.json']));
        $this->assertSame([303, url('/me/agents'), ['client_id' => [self::REFUSED]]], $unknown);
        $this->assertSame($unknown, $this->answer($this->revoke(['client_id' => '019a9a00-0000-7000-8000-0000000000ff'])), 'unknown');

        $bobs = $this->thirdParty('bobs');
        $this->allow($bobs, null, ['openid'], User::fixture('Bob'));
        $this->assertSame($unknown, $this->answer($this->revoke(['client_id' => $bobs->id])), "another person's");

        $dead = $this->registerApp('dead');
        $this->token($dead, self::RESOURCE, ['mcp:use'], revoked: true);
        $this->assertSame($unknown, $this->answer($this->revoke(['client_id' => $dead->id])), 'a revoked token only');

        $retired = $this->thirdParty('retired');
        $this->allow($retired, null, ['openid']);
        $retired->forceFill(['revoked' => true])->save();
        $this->assertSame($unknown, $this->answer($this->revoke(['client_id' => $retired->id])), 'a revoked client');

        $mine = $this->thirdParty('mine');
        $this->allow($mine, null, ['openid']);
        $this->assertSame($unknown, $this->answer($this->post(route('lanyard.agents.revoke', ['client_id' => $mine->id]), ['_token' => session()->token()])), 'in the query string');
        $this->assertSame($unknown, $this->answer($this->revoke(['client_id' => [$mine->id]])), 'not text');

        $this->assertSame(3, DB::table('lanyard_consents')->count());
    }

    public function test_a_guest_is_sent_to_sign_in_and_nothing_is_withdrawn(): void
    {
        $agent = $this->thirdParty('agent');
        $this->allow($agent, null, ['openid']);
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->revoke(['client_id' => $agent->id])->assertRedirect(FakeHost::LOGIN_PATH);

        $this->assertSame(['openid'], app(Consents::class)->remembered($this->userId(), $agent, null));
    }

    private function thirdParty(string $name): Client
    {
        $client = $this->registerApp($name);
        app(Clients::class)->setFirstParty($client, false);

        return $client;
    }

    /** A row as MetadataDocuments stores one: its ID is its document's URL. */
    private function metadataDocumentClient(): Client
    {
        return Client::query()->forceCreate([
            'id' => 'https://agent.example/oauth/client.json',
            'name' => 'agent',
            'secret' => null,
            'redirect_uris' => ['http://127.0.0.1/callback'],
            'post_logout_redirect_uris' => [],
            'grant_types' => ['authorization_code'],
            'scopes' => ['openid', 'mcp:use'],
            'access' => ClientAccess::Everyone,
            'first_party' => false,
            'metadata_document' => true,
        ]);
    }

    /** @param  list<string>  $scopes */
    private function allow(Client $client, ?string $resource, array $scopes, ?User $user = null): void
    {
        app(Consents::class)->remember((string) ($user ?? $this->ada)->getKey(), $client, $resource, $scopes);
    }

    /** @param  list<string>  $scopes */
    private function token(Client $client, ?string $resource, array $scopes, bool $revoked = false, string $expiresAt = '2026-11-23 11:00:00', string $createdAt = '2026-11-23 09:00:00'): void
    {
        (new AccessToken)->forceFill([
            'id' => bin2hex(random_bytes(40)),
            'user_id' => $this->userId(),
            'client_id' => $client->id,
            'scopes' => $scopes,
            'revoked' => $revoked,
            'expires_at' => CarbonImmutable::parse($expiresAt),
            'resource' => $resource,
            'created_at' => CarbonImmutable::parse($createdAt),
        ])->save();
    }

    /** @return list<YourAgent> */
    private function agents(): array
    {
        return app(YourAgents::class)->of($this->userId());
    }

    private function userId(): string
    {
        return (string) $this->ada->getKey();
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return TestResponse<Response>
     */
    private function revoke(array $fields): TestResponse
    {
        return $this->post(route('lanyard.agents.revoke'), ['_token' => session()->token(), ...$fields]);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array{0: int, 1: string|null, 2: array<string, list<string>>|null}
     */
    private function answer(TestResponse $response): array
    {
        $errors = session('errors');

        return [$response->getStatusCode(), $response->headers->get('Location'), $errors instanceof ViewErrorBag ? $errors->getBag('default')->toArray() : null];
    }
}
