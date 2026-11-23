<?php

namespace Lanyard\Tests\Feature;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\OAuth\Revocations;
use Lanyard\Security\Secrets;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * The revocation endpoint (RFC 7009, choice 29): a refresh token takes its
 * chain, an access token only itself, and anything else, another client's
 * token included, gets the same 200 and changes nothing.
 */
final class RevocationTest extends TestCase
{
    use SignsIn;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = $this->registerApp('app');
        app(Clients::class)->setRefreshTokens($this->client, true);
        $this->host()->signIn(User::fixture('Ada'));
    }

    public function test_a_refresh_token_takes_its_chain_and_the_chains_access_tokens(): void
    {
        $signIn = $this->signIn();
        $refreshed = $this->refresh($signIn['refresh_token'])->assertOk()->json();
        $other = $this->signIn();

        // The token the chain began with, used already: the chain still goes.
        $this->revoke($signIn['refresh_token'])->assertOk()->assertContent('');

        $chain = RefreshToken::query()->where('chain_id', $this->stored($signIn['refresh_token'])->chain_id);
        $this->assertSame(2, $chain->clone()->count());
        $this->assertSame(0, $chain->clone()->where('revoked', false)->count());
        $this->assertSame(0, AccessToken::query()->whereIn('id', $chain->clone()->select('access_token_id'))->where('revoked', false)->count());
        $this->withToken($refreshed['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        $this->refresh($refreshed['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);

        $this->withToken($other['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
        $this->refresh($other['refresh_token'])->assertOk();
    }

    public function test_an_access_token_takes_only_itself(): void
    {
        $signIn = $this->signIn();

        $this->withBasicAuth($this->client->id, $this->secretOf('app'))->post(route('lanyard.revoke'), ['token' => $signIn['access_token']])->assertOk();

        $this->withToken($signIn['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        $refreshed = $this->refresh($signIn['refresh_token'])->assertOk()->json();
        $this->withToken($refreshed['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
    }

    public function test_another_clients_token_or_one_that_isnt_ours_gets_200_and_changes_nothing(): void
    {
        $other = $this->registerApp('other');
        app(Clients::class)->setRefreshTokens($other, true);
        $theirs = $this->redeem($other, $this->codeFor($other))->assertOk()->json();
        $ours = $this->signIn();
        [$refreshTokenId] = explode('.', $ours['refresh_token']);
        [$accessTokenId] = explode('.', $ours['access_token']);
        $before = $this->revokedRows();

        foreach ([
            $theirs['refresh_token'],
            $theirs['access_token'],
            'not-a-token',
            "{$refreshTokenId}.not-its-mac",
            $accessTokenId.'.'.app(Secrets::class)->sign(Secrets::REFRESH_TOKENS, $accessTokenId),
            $refreshTokenId.'.'.app(Secrets::class)->sign(Secrets::ACCESS_TOKENS, $refreshTokenId),
        ] as $token) {
            $this->revoke($token)->assertOk()->assertContent('');
        }

        $this->assertSame($before, $this->revokedRows());
        $this->withToken($theirs['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
        $this->refresh($theirs['refresh_token'], $other)->assertOk();
        $this->refresh($ours['refresh_token'])->assertOk();
    }

    public function test_a_wrong_or_unknown_hint_is_ignored(): void
    {
        [$first, $second, $third] = [$this->signIn(), $this->signIn(), $this->signIn()];

        $this->revoke($first['refresh_token'], ['token_type_hint' => 'access_token'])->assertOk();
        $this->revoke($second['access_token'], ['token_type_hint' => 'refresh_token'])->assertOk();
        $this->revoke($third['refresh_token'], ['token_type_hint' => 'id_token'])->assertOk();

        $this->refresh($first['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->withToken($first['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        $this->withToken($second['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        $this->refresh($second['refresh_token'])->assertOk();
        $this->refresh($third['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
    }

    public function test_a_public_client_revokes_its_own_refresh_token_with_its_client_id_alone(): void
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
        $refresh = fn (string $token) => $this->post(route('lanyard.token'), ['grant_type' => 'refresh_token', 'refresh_token' => $token, 'client_id' => $native->id]);
        $refreshed = $refresh($tokens['refresh_token'])->assertOk()->json();

        $this->post(route('lanyard.revoke'), ['token' => $refreshed['refresh_token'], 'client_id' => $native->id])->assertOk();

        $refresh($refreshed['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->withToken($refreshed['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();

        // Anyone can name a public client, and gets nothing of another client's by it.
        $ours = $this->signIn();
        $this->post(route('lanyard.revoke'), ['token' => $ours['refresh_token'], 'client_id' => $native->id])->assertOk();
        $this->refresh($ours['refresh_token'])->assertOk();

        $this->post(route('lanyard.revoke'), ['token' => 'not-a-token', 'client_id' => $native->id, 'client_secret' => 'a-secret-it-has-none-of'])
            ->assertUnauthorized()->assertJson(['error' => 'invalid_client']);
    }

    /** @return iterable<string, array{string, ?string, ?string}> how the client tries: the way, its ID and its secret */
    public static function failedAuthentications(): iterable
    {
        yield 'a wrong secret in Basic' => ['basic', 'app', 'wrong'];
        yield 'an unknown client in Basic' => ['basic', 'nobody', 'app\'s secret'];
        yield 'no secret in Basic' => ['basic', 'app', ''];
        yield 'a wrong secret in the form' => ['form', 'app', 'wrong'];
        yield 'an unknown client in the form' => ['form', 'nobody', 'app\'s secret'];
        yield 'no secret in the form' => ['form', 'app', null];
        yield 'an empty secret in the form' => ['form', 'app', ''];
        yield 'no credentials at all' => ['form', null, null];
    }

    #[DataProvider('failedAuthentications')]
    public function test_a_client_that_doesnt_authenticate_gets_invalid_client_and_nothing_changes(string $way, ?string $id, ?string $secret): void
    {
        $signIn = $this->signIn();
        $id = $id === 'app' ? $this->client->id : $id;
        $secret = $secret === 'app\'s secret' ? $this->secretOf('app') : $secret;

        $response = $way === 'basic'
            ? $this->withBasicAuth((string) $id, (string) $secret)->post(route('lanyard.revoke'), ['token' => $signIn['refresh_token']])
            : $this->post(route('lanyard.revoke'), array_filter(['token' => $signIn['refresh_token'], 'client_id' => $id, 'client_secret' => $secret], fn (?string $value) => $value !== null));

        $response->assertUnauthorized()->assertJson(['error' => 'invalid_client']);
        $way === 'basic' ? $response->assertHeader('WWW-Authenticate', 'Basic realm="OAuth"') : $response->assertHeaderMissing('WWW-Authenticate');
        $this->refresh($signIn['refresh_token'])->assertOk();
    }

    public function test_credentials_sent_two_ways_at_once_are_refused_unless_the_body_only_names_the_same_client(): void
    {
        $signIn = $this->signIn();
        $basic = fn (array $form) => $this->withBasicAuth($this->client->id, $this->secretOf('app'))->post(route('lanyard.revoke'), ['token' => $signIn['access_token'], ...$form]);

        $basic(['client_secret' => $this->secretOf('app')])->assertBadRequest()->assertJson(['error' => 'invalid_request']);
        $basic(['client_id' => 'another'])->assertBadRequest()->assertJson(['error' => 'invalid_request']);
        $this->withToken($signIn['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();

        $basic(['client_id' => $this->client->id])->assertOk();
        $this->withToken($signIn['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
    }

    public function test_the_token_is_read_from_the_body_only(): void
    {
        $signIn = $this->signIn();

        $this->post(route('lanyard.revoke'), ['client_id' => $this->client->id, 'client_secret' => $this->secretOf('app')])
            ->assertBadRequest()->assertJson(['error' => 'invalid_request']);
        $this->post(route('lanyard.revoke', ['token' => $signIn['refresh_token']]), ['client_id' => $this->client->id, 'client_secret' => $this->secretOf('app')])
            ->assertBadRequest()->assertJson(['error' => 'invalid_request']);

        $this->refresh($signIn['refresh_token'])->assertOk();
    }

    public function test_revocations_count_with_token_requests_against_the_client_and_failures_against_the_address(): void
    {
        config(['lanyard.rate_limits.token_per_minute' => 3, 'lanyard.rate_limits.failed_authentication_per_minute' => 2]);
        $signIn = $this->signIn();

        $this->revoke('not-a-token')->assertOk();
        $this->revoke('not-a-token')->assertOk();
        $this->revoke($signIn['refresh_token'])->assertTooManyRequests()->assertHeader('Retry-After')->assertJson(['error' => 'invalid_request']);
        $this->refresh($signIn['refresh_token'])->assertTooManyRequests();

        $other = $this->registerApp('other');
        $wrong = ['token' => 'not-a-token', 'client_id' => $other->id, 'client_secret' => 'wrong'];
        $this->post(route('lanyard.revoke'), $wrong)->assertUnauthorized();
        $this->post(route('lanyard.revoke'), $wrong)->assertUnauthorized();
        $this->post(route('lanyard.revoke'), $wrong)->assertTooManyRequests();

        $this->revoke('not-a-token', client: $other)->assertOk();
    }

    public function test_the_endpoint_is_server_to_server_throttled_as_the_token_endpoint_is(): void
    {
        $router = app(Router::class);
        $middleware = fn (string $name) => $router->gatherRouteMiddleware($router->getRoutes()->getByName($name) ?? $this->fail("No {$name} route."));

        $this->assertSame($middleware('lanyard.token'), $middleware('lanyard.revoke'), 'No session, no CSRF check, the token endpoint\'s throttle.');
        $this->assertSame('/oidc/revoke', route('lanyard.revoke', absolute: false));
    }

    public function test_discovery_names_the_endpoint_and_its_authentication_methods(): void
    {
        $discovery = $this->getJson(route('lanyard.discovery'))->assertOk();

        $this->assertSame('https://idp.example/oidc/revoke', $discovery->json('revocation_endpoint'));
        $this->assertSame(['client_secret_basic', 'client_secret_post', 'none'], $discovery->json('revocation_endpoint_auth_methods_supported'));
    }

    /**
     * A refresh of the chain under way, or one that comes after, can't leave
     * a token of it live: the revocation locks the client before reading
     * the chain, as a removal does, and a refresh, holding the client shared,
     * reads its token locked, so it sees a revocation that committed while
     * it waited.
     */
    public function test_revoking_a_chain_locks_the_client_first_and_a_refresh_reads_its_token_locked(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
            $this->markTestSkipped('SQLite takes no row locks: it lets one writer in at a time.');
        }
        $signIn = $this->signIn();
        $outside = DB::transactionLevel();

        $timeline = $this->queriesDuring(fn () => $this->revoke($signIn['refresh_token'])->assertOk());

        $locked = $this->firstOf($timeline, fn (array $query) => str_contains($query['sql'], 'lanyard_clients') && str_ends_with($query['sql'], ' for update'));
        $read = $this->firstOf($timeline, fn (array $query) => str_starts_with($query['sql'], 'select chain_id from lanyard_refresh_tokens'));
        $revoked = $this->firstOf($timeline, fn (array $query) => str_starts_with($query['sql'], 'update lanyard_refresh_tokens') && str_contains($query['sql'], 'revoked'));
        $this->assertTrue($locked < $read && $read < $revoked, 'The client is locked before the chain is read and revoked.');
        $this->assertNotContains('commit', array_column(array_slice($timeline, $locked, $revoked - $locked + 1), 'sql'));
        $this->assertGreaterThan($outside, min($timeline[$locked]['level'], $timeline[$revoked]['level']), 'In a transaction of its own.');

        $other = $this->signIn();
        $timeline = $this->queriesDuring(fn () => $this->refresh($other['refresh_token'])->assertOk());

        $read = $this->firstOf($timeline, fn (array $query) => str_starts_with($query['sql'], 'select * from lanyard_refresh_tokens') && str_ends_with($query['sql'], ' for update'));
        $marked = $this->firstOf($timeline, fn (array $query) => str_starts_with($query['sql'], 'update lanyard_refresh_tokens set used_at'));
        $this->assertLessThan($marked, $read, 'The refresh reads its token locked before marking it used.');
    }

    /**
     * Every other revocation of a whole chain or of an agent waits for a
     * refresh under way too, as chainAt() does: a reused refresh token, a
     * code redeemed again and a withdrawn agent lock the client before they
     * revoke. Unlocked, PostgreSQL's update doesn't see the tokens that
     * refresh stores after it began, and they stay live.
     */
    public function test_reuse_a_code_redeemed_again_and_a_withdrawn_agent_lock_the_client_before_revoking(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
            $this->markTestSkipped('SQLite takes no row locks: it lets one writer in at a time.');
        }
        $outside = DB::transactionLevel();

        $signIn = $this->signIn();
        $this->refresh($signIn['refresh_token'])->assertOk();
        $this->assertLocksTheClientBeforeRevoking($outside, fn () => $this->refresh($signIn['refresh_token'])->assertBadRequest(), 'A reuse');

        $code = $this->codeFor($this->client);
        $this->redeem($this->client, $code)->assertOk();
        $this->assertLocksTheClientBeforeRevoking($outside, fn () => $this->redeem($this->client, $code)->assertBadRequest(), 'A code redeemed again');

        $this->signIn();
        $this->assertLocksTheClientBeforeRevoking($outside, fn () => app(Revocations::class)->ofAgent((string) User::query()->value('id'), $this->client), 'A withdrawn agent');
    }

    /** A refresh for a resource holds its client shared too (Resources::lockedOwner()), so dropping the resource waits for it. */
    public function test_a_resource_its_client_stops_owning_is_revoked_under_the_clients_lock(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
            $this->markTestSkipped('SQLite takes no row locks: it lets one writer in at a time.');
        }
        $outside = DB::transactionLevel();
        app(Resources::class)->set($this->client, ['https://app.example/mcp']);

        $this->assertLocksTheClientBeforeRevoking($outside, fn () => app(Resources::class)->set($this->client, []), 'A resource dropped');
    }

    private function assertLocksTheClientBeforeRevoking(int $outside, Closure $run, string $what): void
    {
        $timeline = $this->queriesDuring($run);

        $locked = $this->firstOf($timeline, fn (array $query) => str_contains($query['sql'], 'lanyard_clients') && str_ends_with($query['sql'], ' for update'));
        $revoked = [
            $this->firstOf($timeline, fn (array $query) => str_starts_with($query['sql'], 'update lanyard_access_tokens') && str_contains($query['sql'], 'revoked')),
            $this->firstOf($timeline, fn (array $query) => str_starts_with($query['sql'], 'update lanyard_refresh_tokens') && str_contains($query['sql'], 'revoked')),
        ];
        $this->assertLessThan(min($revoked), $locked, "{$what} locks the client before it revokes.");
        $this->assertNotContains('commit', array_column(array_slice($timeline, $locked, max($revoked) - $locked + 1), 'sql'), "{$what} revokes under the lock.");
        $this->assertGreaterThan($outside, min($timeline[$locked]['level'], $timeline[max($revoked)]['level']), "{$what} locks in a transaction of its own.");
    }

    /** @return array{access_token: string, refresh_token: string} */
    private function signIn(): array
    {
        $tokens = $this->redeem($this->client, $this->codeFor($this->client))->assertOk()->json();
        $this->assertArrayHasKey('refresh_token', $tokens);

        return $tokens;
    }

    /**
     * @param  array<string, string>  $parameters
     * @return TestResponse<Response>
     */
    private function revoke(string $token, array $parameters = [], ?Client $client = null): TestResponse
    {
        $client ??= $this->client;

        return $this->post(route('lanyard.revoke'), ['token' => $token, 'client_id' => $client->id, 'client_secret' => $this->secretOf($client->name), ...$parameters]);
    }

    /** @return TestResponse<Response> */
    private function refresh(string $refreshToken, ?Client $client = null): TestResponse
    {
        $client ??= $this->client;

        return $this->post(route('lanyard.token'), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
        ]);
    }

    private function stored(string $refreshToken): RefreshToken
    {
        return RefreshToken::query()->findOrFail(explode('.', $refreshToken)[0]);
    }

    /** @return array{array<mixed>, array<mixed>} the IDs of the revoked access tokens and refresh tokens, in order */
    private function revokedRows(): array
    {
        return [
            AccessToken::query()->where('revoked', true)->orderBy('id')->pluck('id')->all(),
            RefreshToken::query()->where('revoked', true)->orderBy('id')->pluck('id')->all(),
        ];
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
