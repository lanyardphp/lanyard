<?php

namespace Lanyard\Tests\Feature;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\RaisedMinimums;
use Lanyard\Clients\Clients;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refresh can't step up: once the person may no longer use
 * the client, or a minimum level they're held to there is above the one
 * the chain was issued at, a refresh is refused and the chain revoked,
 * whether or not anything signed them out and whatever the sweep has
 * reached.
 */
final class RefreshRefusalsTest extends TestCase
{
    use SignsIn;

    private Client $client;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        $this->client = $this->registerApp('app');
        app(Clients::class)->setRefreshTokens($this->client, true);
        $this->ada = User::fixture('Ada');
        app(Groups::class)->create('devs', null, null);
        app(Members::class)->add('devs', $this->ada->email, null, null);
    }

    public function test_a_removal_refuses_the_refresh(): void
    {
        $refreshToken = $this->signIn('low');

        app(Assignments::class)->setAccess($this->client, ClientAccess::Assigned, null);

        $this->assertRefusedAndChainRevoked($refreshToken);
    }

    public function test_a_person_who_is_gone_cant_refresh(): void
    {
        $refreshToken = $this->signIn('low');

        $this->ada->delete();

        $this->assertRefusedAndChainRevoked($refreshToken);
    }

    public function test_a_minimum_applied_now_refuses_the_refresh(): void
    {
        $refreshToken = $this->signIn('low');

        app(Clients::class)->setMinimumAcr($this->client, 'high', null);
        app(RaisedMinimums::class)->applyAt($this->client);

        $this->assertRefusedAndChainRevoked($refreshToken);
    }

    public function test_an_assignment_that_expired_before_the_sweep_reached_it_refuses_the_refresh(): void
    {
        app(Assignments::class)->setAccess($this->client, ClientAccess::Assigned, null);
        app(Assignments::class)->assignPerson($this->client, $this->ada->email, '+10 minutes', null);
        $refreshToken = $this->refresh($this->signIn('low'))->assertOk()->json('refresh_token');

        $this->travel(10)->minutes();

        $this->assertRefusedAndChainRevoked($refreshToken);
        $this->assertNull(DB::table('lanyard_client_assignments')->value('ended_at'), 'The sweep hasn\'t reached it.');
    }

    /** Raised without "apply now": nothing signed the person out, and the refresh asks itself. */
    #[DataProvider('floors')]
    public function test_a_raised_floor_refuses_a_chain_below_it(string $floor): void
    {
        $refreshToken = $this->signIn('low');

        $this->raise($floor, 'high');

        $this->assertRefusedAndChainRevoked($refreshToken);
    }

    /** @return array<string, array{string}> */
    public static function floors(): array
    {
        return ['the client\'s' => ['client'], 'a group\'s' => ['group'], 'the provider\'s' => ['provider']];
    }

    public function test_a_chain_issued_at_the_raised_floor_still_refreshes(): void
    {
        $refreshToken = $this->signIn('high');

        foreach (['client', 'group', 'provider'] as $floor) {
            $this->raise($floor, 'high');
        }

        $this->refresh($refreshToken)->assertOk();
    }

    /**
     * A chain is held to the minimums by the level the session met, not by
     * its acr: an app asking for the weakest level as essential gets that
     * acr back from a session that met a higher minimum, and still
     * refreshes, again after the token it got is refreshed in turn.
     */
    public function test_a_chain_whose_essential_acr_is_below_the_minimum_its_session_met_still_refreshes(): void
    {
        $this->raise('client', 'high');
        $this->host()->signIn($this->ada, 'high');
        $location = (string) $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $this->client->id,
            'redirect_uri' => $this->client->redirect_uris[0],
            'scope' => 'openid email profile',
            'state' => 'the-state',
            'claims' => json_encode(['id_token' => ['acr' => ['essential' => true, 'values' => ['low']]]]),
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
        ]))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertIsString($query['code'] ?? null);
        $refreshToken = (string) $this->redeem($this->client, $query['code'])->assertOk()->json('refresh_token');
        $this->assertSame('low', RefreshToken::query()->sole()->acr, 'The chain\'s acr answers what the app asked.');

        $next = (string) $this->refresh($refreshToken)->assertOk()->json('refresh_token');

        $this->refresh($next)->assertOk();
    }

    public function test_a_floor_the_host_doesnt_declare_refuses_every_chain(): void
    {
        $refreshToken = $this->signIn('high');

        config(['lanyard.minimum_acr' => 'highest']);

        $this->assertRefusedAndChainRevoked($refreshToken);
    }

    /**
     * A refresh while a removal of the person's access is under way either
     * waits for the removal or makes it wait, as a code's redemption does
     * (RemovalTest): the client is read with a shared lock before the token
     * is marked used, so a refresh and a removal take the client first and
     * the tokens after, and access is asked in the transaction that stores
     * the next tokens.
     */
    public function test_a_refresh_locks_the_client_before_the_token_and_asks_about_access_in_the_same_transaction(): void
    {
        $shared = match (DB::connection()->getDriverName()) {
            'pgsql' => ' for share',
            'mysql', 'mariadb' => ' lock in share mode',
            default => $this->markTestSkipped('SQLite takes no row locks: it lets one writer in at a time.'),
        };
        app(Assignments::class)->setAccess($this->client, ClientAccess::Assigned, null);
        app(Assignments::class)->assignPerson($this->client, $this->ada->email, null, null);
        $refreshToken = $this->signIn('low');
        $outside = DB::transactionLevel();

        $timeline = $this->queriesDuring(fn () => $this->refresh($refreshToken)->assertOk());

        $locked = $this->firstOf($timeline, fn (array $query) => str_contains($query['sql'], 'lanyard_clients') && str_ends_with($query['sql'], $shared));
        $marked = $this->firstOf($timeline, fn (array $query) => str_starts_with($query['sql'], 'update lanyard_refresh_tokens set used_at'));
        $asked = $this->firstOf($timeline, fn (array $query) => str_contains($query['sql'], 'lanyard_client_assignments'));
        $stored = $this->firstOf($timeline, fn (array $query) => str_starts_with($query['sql'], 'insert into lanyard_refresh_tokens'));
        $this->assertTrue($locked < $marked && $marked < $asked && $asked < $stored, 'The client is locked before the token is marked, and access asked before the next token is stored.');
        $this->assertNotContains('commit', array_column(array_slice($timeline, $locked, $stored - $locked + 1), 'sql'));
        $this->assertGreaterThan($outside, min($timeline[$locked]['level'], $timeline[$asked]['level'], $timeline[$stored]['level']), 'In a transaction of its own.');
    }

    private function signIn(string $acr): string
    {
        $this->host()->signIn($this->ada, $acr);

        return (string) $this->redeem($this->client, $this->codeFor($this->client))->assertOk()->json('refresh_token');
    }

    private function raise(string $floor, string $acr): void
    {
        if ($floor === 'client') {
            app(Clients::class)->setMinimumAcr($this->client, $acr, null);
        }

        if ($floor === 'group') {
            app(Groups::class)->setMinimumAcr('devs', $acr, null);
        }

        if ($floor === 'provider') {
            config(['lanyard.minimum_acr' => $acr]);
        }
    }

    /** @return TestResponse<Response> */
    private function refresh(string $refreshToken): TestResponse
    {
        return $this->post(route('lanyard.token'), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $this->client->id,
            'client_secret' => $this->secretOf('app'),
        ]);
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

    private function assertRefusedAndChainRevoked(string $refreshToken): void
    {
        $this->refresh($refreshToken)->assertBadRequest()->assertJson(['error' => 'invalid_grant']);

        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists(), 'Every refresh token of the chain is revoked.');
        $this->assertFalse(AccessToken::query()->where('revoked', false)->exists(), 'And every access token of it.');
    }
}
