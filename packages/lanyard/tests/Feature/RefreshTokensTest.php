<?php

namespace Lanyard\Tests\Feature;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Events\RefreshTokenReused;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\OAuth\RefreshTokens;
use Lanyard\Security\Secrets;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refresh tokens: only for a client registered for
 * them, Lanyard's own format, rotated on every use, a reuse revoking the
 * chain, and none working once the IdP session behind it is over or the
 * token has expired, whatever the sweep has reached.
 */
final class RefreshTokensTest extends TestCase
{
    use RunsCommands;
    use SignsIn;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        $this->client = $this->registerApp('app');
        app(Clients::class)->setRefreshTokens($this->client, true);
        $this->host()->signIn(User::fixture('Ada'));
    }

    public function test_a_refresh_rotates_the_token_and_hands_on_what_it_was_issued_for(): void
    {
        $claims = ['userinfo' => ['email' => ['essential' => true]]];
        $tokens = $this->redeem($this->client, $this->codeWith(['claims' => json_encode($claims), 'scope' => 'openid email']))->assertOk()->json();

        $refreshed = $this->refresh($this->client, $tokens['refresh_token'])->assertOk()->json();

        $this->assertNotSame($tokens['refresh_token'], $refreshed['refresh_token']);
        [$old, $new] = [$this->stored($tokens['refresh_token']), $this->stored($refreshed['refresh_token'])];
        $this->assertNotNull($old->used_at, 'The old token is marked used.');
        $this->assertNull($new->used_at);
        $this->assertSame(
            $old->only(['chain_id', 'client_id', 'user_id', 'scopes', 'acr', 'idp_session_id', 'resource']),
            $new->only(['chain_id', 'client_id', 'user_id', 'scopes', 'acr', 'idp_session_id', 'resource']),
        );
        $this->assertSame(['openid', 'email'], $new->scopes);
        $this->assertEquals(app(RefreshTokens::class)->contextOf($old), app(RefreshTokens::class)->contextOf($new));
        $this->assertSame($claims, app(RefreshTokens::class)->contextOf($new)['claims']->toArray());
        $this->assertSame($new->access_token_id, AccessToken::query()->where('revoked', false)->sole()->id, 'Only the new access token is live.');
        $this->assertSame($old->idp_session_id, AccessToken::query()->findOrFail($new->access_token_id)->idp_session_id);
        $this->withToken($refreshed['access_token'])->getJson(route('lanyard.userinfo'))->assertOk()->assertJsonStructure(['sub', 'email']);
    }

    public function test_a_refresh_may_narrow_the_scopes_and_the_next_token_keeps_them_all(): void
    {
        $tokens = $this->signIn();
        $this->refresh($this->client, $tokens['refresh_token'], ['scope' => 'openid groups'])->assertBadRequest()->assertJson(['error' => 'invalid_scope']);
        $this->assertNull($this->stored($tokens['refresh_token'])->used_at, 'The refused refresh left the token unused.');

        $narrowed = $this->refresh($this->client, $tokens['refresh_token'], ['scope' => 'openid'])->assertOk()->json();

        $this->assertSame(['openid'], AccessToken::query()->where('revoked', false)->sole()->scopes);
        $this->assertSame(['openid', 'email', 'profile'], $this->stored($narrowed['refresh_token'])->scopes);
        $this->refresh($this->client, $narrowed['refresh_token'], ['scope' => 'openid email'])->assertOk();
    }

    public function test_a_reused_token_revokes_its_chain_and_says_so_by_ids(): void
    {
        Event::fake([RefreshTokenReused::class]);
        $tokens = $this->signIn();
        $refreshed = $this->refresh($this->client, $tokens['refresh_token'])->assertOk()->json();

        $this->refresh($this->client, $tokens['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);

        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists());
        $this->assertFalse(AccessToken::query()->where('revoked', false)->exists());
        $this->withToken($refreshed['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        $this->refresh($this->client, $refreshed['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $new = $this->stored($refreshed['refresh_token']);
        Event::assertDispatched(RefreshTokenReused::class, fn (RefreshTokenReused $event) => [$event->clientId, $event->userId, $event->chainId, $event->idpSessionId]
            === [$this->client->id, $new->user_id, $new->chain_id, $new->idp_session_id]);
        Event::assertDispatchedTimes(RefreshTokenReused::class, 1);
    }

    public function test_a_reuse_leaves_other_chains_alone(): void
    {
        $first = $this->signIn();
        $second = $this->signIn();
        $this->refresh($this->client, $first['refresh_token'])->assertOk();

        $this->refresh($this->client, $first['refresh_token'])->assertBadRequest();

        $this->refresh($this->client, $second['refresh_token'])->assertOk();
    }

    /**
     * Marking the token used and storing the tokens that replace it commit
     * together, so a second refresh with the same token waits on the row the
     * first one marked (PostgreSQL and MySQL; SQLite lets one writer in at a
     * time) and then finds it used: a reuse, whose chain holds the first
     * one's tokens.
     */
    public function test_of_two_refreshes_with_one_token_the_second_waits_for_the_first_and_is_a_reuse(): void
    {
        $tokens = $this->signIn();
        $outside = DB::transactionLevel();

        $timeline = $this->queriesDuring(fn () => $this->refresh($this->client, $tokens['refresh_token'])->assertOk());

        $marked = $this->firstOf($timeline, fn (array $entry) => str_starts_with($entry['sql'], 'update lanyard_refresh_tokens set used_at') && str_ends_with($entry['sql'], 'and used_at is null'));
        $stored = $this->firstOf($timeline, fn (array $entry) => str_starts_with($entry['sql'], 'insert into lanyard_refresh_tokens'));
        $between = array_slice($timeline, $marked, $stored - $marked + 1);
        $this->assertLessThan($stored, $marked);
        $this->assertNotContains('commit', array_column($between, 'sql'), 'Nothing commits between marking the token and storing the next one.');
        $this->assertSame([], array_filter($between, fn (array $entry) => $entry['level'] <= $outside), 'In a transaction of its own.');

        $this->refresh($this->client, $tokens['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);

        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists());
        $this->assertFalse(AccessToken::query()->where('revoked', false)->exists());
    }

    public function test_an_ended_session_revokes_the_chain_and_refuses_the_refresh(): void
    {
        $tokens = $this->signIn();
        $refreshed = $this->refresh($this->client, $tokens['refresh_token'])->assertOk()->json();

        $this->host()->endTheHostsWay();

        $this->refresh($this->client, $refreshed['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists());
    }

    /** Idled out or expired at the host, and nothing has said so yet: the refresh asks the host, and revokes the chain itself. */
    public function test_a_host_session_that_is_over_revokes_the_chain_before_the_sweep_notices(): void
    {
        $tokens = $this->signIn();
        $refreshed = $this->refresh($this->client, $tokens['refresh_token'])->assertOk()->json();

        $this->host()->lapse();

        $this->refresh($this->client, $refreshed['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists());
        $this->withToken($refreshed['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        $this->assertNull(DB::table('lanyard_sessions')->value('ended_at'), 'The IdP session is the sweep\'s to end, with its logout tokens.');
    }

    public function test_a_token_works_until_it_expires_by_laravels_clock_whatever_the_sweep_has_reached(): void
    {
        $this->freezeTime();
        config(['lanyard.refresh_tokens.ttl' => 3600]);
        $tokens = $this->signIn();

        $this->travel(3599)->seconds();
        $refreshed = $this->refresh($this->client, $tokens['refresh_token'])->assertOk()->json();

        $this->travel(3600)->seconds();
        $this->refresh($this->client, $refreshed['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->assertFalse($this->stored($refreshed['refresh_token'])->revoked, 'Nothing revoked it: the refresh refused it.');
    }

    public function test_tokens_last_fourteen_days_unless_configured(): void
    {
        $this->freezeTime();
        $tokens = $this->signIn();

        $this->assertSame(now()->addDays(14)->getTimestamp(), $this->stored($tokens['refresh_token'])->expires_at->getTimestamp());
    }

    public function test_a_client_without_the_grant_gets_no_refresh_token_and_cant_refresh(): void
    {
        $tokens = $this->signIn();
        $other = $this->registerApp('other');

        $this->assertArrayNotHasKey('refresh_token', $this->redeem($other, $this->codeFor($other))->assertOk()->json());
        $this->assertSame(1, RefreshToken::query()->count());

        app(Clients::class)->setRefreshTokens($this->client, false);

        $this->refresh($this->client, $tokens['refresh_token'])->assertBadRequest()->assertJson(['error' => 'unauthorized_client']);
        $this->assertTrue($this->stored($tokens['refresh_token'])->revoked, 'Turned off, its refresh tokens are revoked.');
        $this->assertArrayNotHasKey('refresh_token', $this->redeem($this->client, $this->codeFor($this->client))->assertOk()->json());
    }

    public function test_a_token_works_only_for_its_own_client_and_only_as_a_refresh_token(): void
    {
        $tokens = $this->signIn();
        $other = $this->registerApp('other');
        app(Clients::class)->setRefreshTokens($other, true);

        $this->refresh($other, $tokens['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->refresh($this->client, $tokens['access_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->withToken($tokens['refresh_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();

        $this->assertNull($this->stored($tokens['refresh_token'])->used_at, 'Another client\'s attempt neither used nor revoked it.');
        $this->refresh($this->client, $tokens['refresh_token'])->assertOk();
    }

    public function test_a_token_is_its_rows_id_and_a_mac_under_lanyards_own_secret(): void
    {
        $tokens = $this->signIn();
        [$id, $mac] = explode('.', $tokens['refresh_token']);
        $forged = $id.'.'.app(Secrets::class)->sign(Secrets::ACCESS_TOKENS, $id);

        $this->assertTrue(RefreshToken::query()->whereKey($id)->exists());
        $this->assertTrue(app(Secrets::class)->verify(Secrets::REFRESH_TOKENS, $id, $mac));
        $this->refresh($this->client, $forged)->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
    }

    public function test_a_public_client_refreshes_with_its_client_id_alone(): void
    {
        $native = app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'native',
            redirectUris: ['https://native.example/callback'],
            access: ClientAccess::Everyone,
            public: true,
        ));
        app(Clients::class)->setRefreshTokens($native, true);
        $tokens = $this->post(route('lanyard.token'), [
            'grant_type' => 'authorization_code',
            'code' => $this->codeFor($native),
            'redirect_uri' => $native->redirect_uris[0],
            'client_id' => $native->id,
            'code_verifier' => self::VERIFIER,
        ])->assertOk()->json();

        $this->post(route('lanyard.token'), ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $native->id])->assertOk();
    }

    public function test_the_commands_turn_refresh_tokens_on_and_off_and_registering_again_keeps_them(): void
    {
        [$exitCode, $output] = $this->runCommand('lanyard:client-settings', ['client-id' => $this->client->id, '--refresh-tokens' => true]);
        $this->assertSame(0, $exitCode);
        $this->assertContains('"app" gets a refresh token with each sign in: each works once, and none outlives the person\'s session.', $output);
        $this->assertTrue($this->client->refresh()->handlesGrant('refresh_token'));

        $this->assertSame(0, $this->runCommand('lanyard:client', ['name' => 'app', '--id' => $this->client->id, '--redirect-uri' => ['https://app.example/callback'], '--secret' => $this->secretOf('app')])[0]);
        $this->assertSame(['authorization_code', 'refresh_token'], $this->client->refresh()->grant_types);

        [$exitCode, $output] = $this->runCommand('lanyard:client', ['name' => 'app', '--id' => $this->client->id, '--redirect-uri' => ['https://app.example/callback'], '--secret' => $this->secretOf('app'), '--no-refresh-tokens' => true]);
        $this->assertSame(0, $exitCode);
        $this->assertContains('"app" gets no refresh tokens, and those it had are revoked.', $output);
        $this->assertSame(['authorization_code'], $this->client->refresh()->grant_types);

        [$exitCode, $output] = $this->runCommand('lanyard:client', ['name' => 'new', '--redirect-uri' => ['https://new.example/callback'], '--refresh-tokens' => true]);
        $this->assertSame(0, $exitCode);
        $this->assertSame(['authorization_code', 'refresh_token'], Client::query()->where('name', 'new')->sole()->grant_types);
    }

    public function test_both_options_at_once_are_refused(): void
    {
        $refused = [1, ['ERROR  Give --refresh-tokens or --no-refresh-tokens, not both.']];

        $this->assertSame($refused, $this->runCommand('lanyard:client-settings', ['client-id' => $this->client->id, '--refresh-tokens' => true, '--no-refresh-tokens' => true]));
        $this->assertSame($refused, $this->runCommand('lanyard:client', ['name' => 'new', '--redirect-uri' => ['https://new.example/callback'], '--refresh-tokens' => true, '--no-refresh-tokens' => true]));
        $this->assertTrue($this->client->refresh()->handlesGrant('refresh_token'));
        $this->assertFalse(Client::query()->where('name', 'new')->exists(), 'The refused registration left no client behind.');
    }

    public function test_discovery_lists_the_grant(): void
    {
        $this->assertContains('refresh_token', $this->getJson(route('lanyard.discovery'))->json('grant_types_supported'));
    }

    /** @return array{access_token: string, refresh_token: string} */
    private function signIn(): array
    {
        $tokens = $this->redeem($this->client, $this->codeFor($this->client))->assertOk()->json();
        $this->assertArrayHasKey('refresh_token', $tokens);

        return $tokens;
    }

    /** @param  array<string, mixed>  $parameters  what the app asks for beyond SignsIn::codeFor()'s */
    private function codeWith(array $parameters): string
    {
        $location = (string) $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $this->client->id,
            'redirect_uri' => $this->client->redirect_uris[0],
            'scope' => 'openid email profile',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ]))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $code = $query['code'] ?? '';

        return is_string($code) ? $code : '';
    }

    /**
     * @param  array<string, string>  $parameters
     * @return TestResponse<Response>
     */
    private function refresh(Client $client, string $refreshToken, array $parameters = []): TestResponse
    {
        return $this->post(route('lanyard.token'), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
            ...$parameters,
        ]);
    }

    private function stored(string $refreshToken): RefreshToken
    {
        return RefreshToken::query()->findOrFail(explode('.', $refreshToken)[0]);
    }

    /**
     * The queries the run sends, lower case and unquoted, with the level of
     * transaction each ran in, and each commit.
     *
     * @return list<array{sql: string, level: int}>
     */
    private function queriesDuring(Closure $run): array
    {
        $timeline = [];
        DB::listen(function (QueryExecuted $query) use (&$timeline) {
            $timeline[] = ['sql' => str_replace(['"', '`'], '', strtolower($query->sql)), 'level' => $query->connection->transactionLevel()];
        });
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $commit) use (&$timeline) {
            $timeline[] = ['sql' => 'commit', 'level' => $commit->connection->transactionLevel()];
        });

        $run();

        return $timeline;
    }

    /**
     * @param  list<array{sql: string, level: int}>  $timeline
     * @param  Closure(array{sql: string, level: int}): bool  $matches
     */
    private function firstOf(array $timeline, Closure $matches): int
    {
        foreach ($timeline as $index => $entry) {
            if ($matches($entry)) {
                return $index;
            }
        }

        $this->fail('No such query among: '.implode("\n", array_column($timeline, 'sql')));
    }
}
