<?php

namespace Lanyard\Tests\Feature;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\RaisedMinimums;
use Lanyard\Agents\YourAgents;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Models\AccessToken;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\Support\Base64Url;
use Lanyard\Testing\FakeHost;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * An agent's token for a resource acts at two clients, the agent's and the
 * resource's: the code, each
 * refresh and the minimums ask about both, a refresh can't move the token
 * to another resource, and since an agent's sign in without openid writes
 * no grant, a removal or "apply now" at either client finds its holder by
 * the token itself.
 */
final class AgentTokensTest extends TestCase
{
    use SignsIn;

    private const string RESOURCE = 'https://app.example/mcp';

    private const string OTHER_RESOURCE = 'https://other.example/mcp';

    private Client $owner;

    private Client $agent;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        $this->owner = $this->registerApp('app');
        app(Resources::class)->set($this->owner, [self::RESOURCE]);
        app(Resources::class)->set($this->registerApp('other'), [self::OTHER_RESOURCE]);
        $this->agent = app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'agent',
            redirectUris: ['https://agent.example/callback'],
            scopes: ['openid', 'mcp:use'],
            secret: $this->secretOf('agent'),
            access: ClientAccess::Everyone,
        ));
        app(Clients::class)->setRefreshTokens($this->agent, true);
        $this->ada = User::fixture('Ada');
        $this->host()->signIn($this->ada);
    }

    /** Redemptions runs for a code without openid too. */
    public function test_a_code_without_openid_redeemed_after_its_session_ended_gets_invalid_grant(): void
    {
        $code = $this->agentCode();

        $this->host()->endTheHostsWay();

        $this->redeem($this->agent, $code)->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->assertFalse(AccessToken::query()->where('revoked', false)->exists(), 'Nothing league stored from the code is live.');
        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists());
    }

    /**
     * On the fake host's two levels (low, high): a chain the
     * agent got at low is refused once the resource's app raises its floor
     * to high, and asking again, the agent is stepped up to it.
     */
    public function test_an_agent_below_the_resources_apps_floor_is_refused_a_refresh_and_stepped_up(): void
    {
        $chain = $this->agentTokens();

        app(Clients::class)->setMinimumAcr($this->owner, 'high', null);

        $this->refresh($chain['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists(), 'The chain is revoked.');
        $this->assertFalse(AccessToken::query()->where('revoked', false)->exists());

        $this->get($this->authorizeUrl())->assertRedirect(FakeHost::STEP_UP_PATH);

        $this->host()->raise('high');
        $stepped = $this->agentTokens();
        $this->refresh($stepped['refresh_token'])->assertOk();
    }

    public function test_a_floor_at_the_resources_app_doesnt_hold_the_agent_elsewhere(): void
    {
        app(Clients::class)->setMinimumAcr($this->owner, 'high', null);

        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($this->authorizeUrl(['resource' => self::OTHER_RESOURCE]))));
    }

    /**
     * Ada never signed in to the app itself, so it holds no
     * grant of hers; her assignment there goes, and the agent's token and
     * chain for the app's resource go with it.
     */
    public function test_a_person_known_to_the_app_only_through_an_agent_loses_access_there_and_the_agents_token_and_chain_are_revoked(): void
    {
        app(Assignments::class)->setAccess($this->owner, ClientAccess::Assigned, null);
        app(Assignments::class)->assignPerson($this->owner, $this->ada->email, null, null);
        $chain = $this->agentTokens();
        $rotated = $this->refresh($chain['refresh_token'])->assertOk()->json();
        $this->assertFalse(DB::table('lanyard_grants')->exists(), 'No grant at either client.');

        app(Assignments::class)->unassignPerson($this->owner, $this->ada->email, null);

        $this->assertFalse(AccessToken::query()->where('revoked', false)->exists(), 'The agent\'s access tokens are revoked.');
        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists(), 'And its chain.');
        $this->refresh($rotated['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->assertSame(1, DB::table('lanyard_security_events')->where(['type' => 'access.removed', 'user_id' => $this->ada->getKey(), 'client_id' => $this->owner->id])->count());
    }

    public function test_a_person_holding_only_an_agents_tokens_is_signed_out_when_the_agents_client_closes(): void
    {
        $chain = $this->agentTokens();
        $other = $this->agentTokens(['resource' => self::OTHER_RESOURCE]);
        $bob = User::fixture('Bob');
        $this->host()->signIn($bob);
        $bobs = $this->agentTokens();

        app(Assignments::class)->assignPerson($this->agent, $bob->email, null, null);
        app(Assignments::class)->setAccess($this->agent, ClientAccess::Assigned, null);

        foreach ([$chain, $other] as $tokens) {
            $this->assertTrue(AccessToken::query()->findOrFail(explode('.', $tokens['access_token'])[0])->revoked);
            $this->refresh($tokens['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        }

        $this->refresh($bobs['refresh_token'])->assertOk();
    }

    public function test_access_lost_at_the_resources_app_between_the_code_and_the_token_gets_invalid_grant(): void
    {
        $code = $this->agentCode();

        app(Assignments::class)->setAccess($this->owner, ClientAccess::Assigned, null);

        $this->redeem($this->agent, $code)->assertBadRequest()->assertJson(['error' => 'invalid_grant', 'hint' => 'The user this code was issued for may no longer use the client the resource belongs to.']);
        $this->assertFalse(AccessToken::query()->where('revoked', false)->exists());
    }

    public function test_access_to_the_resources_app_that_expired_before_the_sweep_refuses_the_refresh(): void
    {
        app(Assignments::class)->setAccess($this->owner, ClientAccess::Assigned, null);
        app(Assignments::class)->assignPerson($this->owner, $this->ada->email, '+10 minutes', null);
        $chain = $this->agentTokens();

        $this->travel(10)->minutes();

        $this->refresh($chain['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists(), 'The chain is revoked.');
        $this->assertNull(DB::table('lanyard_client_assignments')->value('ended_at'), 'The sweep hasn\'t reached it.');
    }

    public function test_a_resource_that_lost_its_client_refuses_the_refresh(): void
    {
        $chain = $this->agentTokens();

        app(Resources::class)->set($this->owner, []);

        $this->refresh($chain['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists());
    }

    /** RFC 8707 2.2: a refresh may only narrow, and one resource is as narrow as it gets. */
    public function test_a_refresh_names_the_chains_resource_again_or_none(): void
    {
        $chain = $this->agentTokens();

        foreach ([[self::OTHER_RESOURCE], [self::RESOURCE, self::OTHER_RESOURCE], ['https://nowhere.example/mcp']] as $resources) {
            $this->refresh($chain['refresh_token'], $resources)->assertBadRequest()->assertJson(['error' => 'invalid_target']);
        }

        $again = $this->refresh($chain['refresh_token'], [self::RESOURCE])->assertOk()->json();
        $this->assertSame(self::RESOURCE, AccessToken::query()->findOrFail(explode('.', $again['access_token'])[0])->resource);
        $none = $this->refresh($again['refresh_token'])->assertOk()->json();
        $this->assertSame(self::RESOURCE, AccessToken::query()->findOrFail(explode('.', $none['access_token'])[0])->resource);
    }

    public function test_a_refresh_of_a_chain_for_this_provider_cant_take_a_resource(): void
    {
        $refreshToken = (string) $this->redeem($this->agent, $this->codeFor($this->agent))->assertOk()->json('refresh_token');

        $this->refresh($refreshToken, [self::RESOURCE])->assertBadRequest()->assertJson(['error' => 'invalid_target']);
        $this->refresh($refreshToken)->assertOk();
    }

    public function test_apply_now_at_the_resources_app_revokes_the_agents_tokens_and_codes_for_it(): void
    {
        $chain = $this->agentTokens();
        $this->agentCode();
        $codeId = AuthCode::query()->where('revoked', false)->sole()->id;
        $elsewhere = $this->agentTokens(['resource' => self::OTHER_RESOURCE]);

        app(Clients::class)->setMinimumAcr($this->owner, 'high', null);
        $this->assertSame([$this->owner->id => 1], app(RaisedMinimums::class)->applyAt($this->owner));

        $this->assertTrue(AccessToken::query()->findOrFail(explode('.', $chain['access_token'])[0])->revoked);
        $this->refresh($chain['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->assertTrue(AuthCode::query()->findOrFail($codeId)->revoked, 'The code for its resource is revoked.');
        $this->refresh($elsewhere['refresh_token'])->assertOk();
    }

    public function test_apply_now_for_a_group_signs_its_members_out_of_the_agent_too(): void
    {
        app(Groups::class)->create('devs', null, null);
        app(Members::class)->add('devs', $this->ada->email, null, null);
        $chain = $this->agentTokens();

        app(Groups::class)->setMinimumAcr('devs', 'high', null);
        $signedOut = app(RaisedMinimums::class)->applyToMembersOf(app(Groups::class)->named('devs'));

        // At whichever of the two comes first: the sign-out there takes the token for both.
        $this->assertSame(1, ($signedOut[$this->owner->id] ?? 0) + ($signedOut[$this->agent->id] ?? 0));
        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists());
        $this->refresh($chain['refresh_token'])->assertBadRequest();
    }

    /**
     * Its access tokens expired, a first-party agent without a consent is
     * on Ada's list by its live chain alone; withdrawing it takes every
     * code and token of hers there, chains whole, and nobody else's.
     */
    public function test_withdrawing_an_agent_revokes_her_codes_and_tokens_there_chains_included(): void
    {
        $this->host()->signIn($bob = User::fixture('Bob'));
        $bobs = $this->agentTokens();
        $this->host()->signIn($this->ada);
        $rotated = $this->refresh($this->agentTokens()['refresh_token'])->assertOk()->json();
        $elsewhere = $this->agentTokens(['resource' => self::OTHER_RESOURCE]);
        $this->agentCode();
        $codeId = AuthCode::query()->where('revoked', false)->sole()->id;

        $this->travel(61)->minutes();
        $this->assertSame([$this->agent->id], array_column(app(YourAgents::class)->of((string) $this->ada->getKey()), 'clientId'));

        $this->post(route('lanyard.agents.revoke'), ['_token' => session()->token(), 'client_id' => $this->agent->id])->assertStatus(303);

        $this->assertFalse(AccessToken::query()->where(['user_id' => $this->ada->getKey(), 'revoked' => false])->exists());
        $this->assertFalse(RefreshToken::query()->where(['user_id' => $this->ada->getKey(), 'revoked' => false])->exists());
        $this->assertTrue(AuthCode::query()->findOrFail($codeId)->revoked);
        $this->refresh($rotated['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->refresh($elsewhere['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->assertSame([], app(YourAgents::class)->of((string) $this->ada->getKey()));
        $this->refresh($bobs['refresh_token'])->assertOk();
        $this->assertSame((string) $bob->getKey(), RefreshToken::query()->where('revoked', false)->sole()->user_id);
    }

    /**
     * A redemption and a refresh of an agent's token lock its client and the
     * resource's in one statement, in ID order, as a removal that covers
     * both (a group's) locks them: one at a time, in another order, the two
     * could each hold one and wait for the other.
     */
    public function test_a_redemption_and_a_refresh_lock_both_clients_at_once_in_id_order(): void
    {
        $both = [$this->agent->id, $this->owner->id];
        $code = $this->agentCode();

        $redeemed = $this->clientLocksDuring(fn () => $this->redeem($this->agent, $code)->assertOk());
        $this->assertCount(1, $redeemed, 'The redemption locks both at once.');
        $this->assertEqualsCanonicalizing($both, $redeemed[0]);

        $chain = $this->agentTokens();
        $refreshed = $this->clientLocksDuring(fn () => $this->refresh($chain['refresh_token'])->assertOk());
        $this->assertCount(1, $refreshed, 'The refresh locks both at once.');
        $this->assertEqualsCanonicalizing($both, $refreshed[0]);
    }

    /**
     * The IDs each query in a transaction reads the clients by, as a list
     * in ID order: the locks, whatever SQL each database gives them (the
     * rows are locked in the order the query reads them).
     *
     * @return list<array<mixed>>
     */
    private function clientLocksDuring(Closure $run): array
    {
        $outside = DB::transactionLevel();
        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks, $outside) {
            $sql = str_replace(['"', '`'], '', strtolower($query->sql));

            if ($query->connection->transactionLevel() > $outside && str_starts_with($sql, 'select * from lanyard_clients where') && str_contains($sql, 'id in (') && str_contains($sql, 'order by id')) {
                $locks[] = array_values(array_filter($query->bindings, is_string(...)));
            }
        });
        $run();

        return $locks;
    }

    /**
     * @param  array<string, string>  $parameters
     * @return array{access_token: string, refresh_token: string}
     */
    private function agentTokens(array $parameters = []): array
    {
        $tokens = $this->redeem($this->agent, $this->agentCode($parameters))->assertOk()->json();
        $this->assertIsString($tokens['refresh_token'] ?? null);

        return $tokens;
    }

    /** @param  array<string, string>  $parameters */
    private function agentCode(array $parameters = []): string
    {
        $query = $this->redirectQuery($this->get($this->authorizeUrl($parameters)));
        $this->assertArrayHasKey('code', $query, json_encode($query) ?: '');

        return (string) $query['code'];
    }

    /** @param  array<string, string>  $parameters */
    private function authorizeUrl(array $parameters = []): string
    {
        return route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $this->agent->id,
            'redirect_uri' => $this->agent->redirect_uris[0],
            'scope' => 'mcp:use',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            'resource' => self::RESOURCE,
            ...$parameters,
        ]);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<int|string, mixed>
     */
    private function redirectQuery(TestResponse $response): array
    {
        parse_str((string) parse_url((string) $response->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * The agent refreshes, naming these resources (repeated, as RFC 8707 sends several).
     *
     * @param  list<string>  $resources
     * @return TestResponse<Response>
     */
    private function refresh(string $refreshToken, array $resources = []): TestResponse
    {
        $body = http_build_query([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $this->agent->id,
            'client_secret' => $this->secretOf('agent'),
        ]).implode('', array_map(fn (string $resource) => '&resource='.urlencode($resource), $resources));
        parse_str($body, $parameters);

        return $this->call('POST', route('lanyard.token'), $parameters, server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: $body);
    }
}
