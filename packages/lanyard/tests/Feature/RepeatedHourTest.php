<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Closure;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Lanyard\Access\Access;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\ExpiredAccess;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Agents\YourAgent;
use Lanyard\Agents\YourAgents;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Models\AccessToken;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\Models\SignalSender;
use Lanyard\Models\SigningKey;
use Lanyard\OAuth\AuthCodes;
use Lanyard\OAuth\Revocations;
use Lanyard\Signals\Effects;
use Lanyard\Signals\ReceivedSignals;
use Lanyard\Signing\SigningKeys;
use Lanyard\Signing\SigningKeyState;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Expiries on a host whose app.timezone has daylight saving: the hour its
 * clocks repeat in autumn neither brings back a token or access that
 * expired in the first pass of it, nor ends one early that expires in the
 * second. Expiries are stored and compared in UTC (UtcDateTime), so each
 * zone behaves as UTC does, the control in each data set. The clock is
 * pinned by Unix time, as a real clock's now is: a wall-clock time in the
 * repeated hour names two moments.
 */
final class RepeatedHourTest extends TestCase
{
    use SignsIn;

    /** New York goes back at 2026-11-01 06:00 UTC (02:00 EDT to 01:00 EST). */
    private const string NEW_YORK_HOUR = '2026-11-01 05:00:00';

    /** Amsterdam and London go back at 2026-10-25 01:00 UTC (03:00 CEST to 02:00 CET, 02:00 BST to 01:00 GMT). */
    private const string EUROPE_HOUR = '2026-10-25 00:00:00';

    private const string RESOURCE = 'https://app.example/mcp';

    /** Lanyard's clock, a Unix time (at()). */
    private int $now = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(ClockInterface::class, new class(fn (): int => $this->now) implements ClockInterface
        {
            /** @param  Closure(): int  $now */
            public function __construct(private Closure $now) {}

            public function now(): CarbonImmutable
            {
                return CarbonImmutable::createFromTimestamp(($this->now)(), date_default_timezone_get());
            }
        });
    }

    /** The zone of the data set this test runs with, as a host's config would set it before Laravel boots. */
    protected function getApplicationTimezone($app)
    {
        $app['config']->set('app.timezone', $this->providedData()[0]);

        return $this->providedData()[0];
    }

    /** @param  string  $hour  when, in UTC, the zone's first pass of the repeated hour begins */
    #[DataProvider('zones')]
    public function test_an_access_token_that_expired_in_the_first_pass_stays_refused_in_the_second(string $zone, string $hour): void
    {
        $this->assertSame($zone, date_default_timezone_get());
        $expiry = self::utc($hour) + 20 * 60;
        $client = $this->registerApp('app');
        $this->at($expiry - 3600);
        $this->host()->signIn(User::fixture('Ada'));
        $token = $this->signInTo($client)['access_token'];

        $this->assertSame(200, $this->userinfoAt($expiry - 1, $token), 'a second before its expiry');
        $this->assertSame(401, $this->userinfoAt($expiry, $token), 'at its expiry');
        $this->assertSame(401, $this->userinfoAt($expiry + 45 * 60, $token), '45 minutes after, in the second pass');
        $this->assertSame(401, $this->userinfoAt($expiry + 3599, $token), 'the second before its wall-clock time comes round again');
        $this->assertSame(401, $this->userinfoAt($expiry + 3600, $token), 'an hour after');
        $this->assertSame(gmdate('Y-m-d H:i:s', $expiry), AccessToken::query()->toBase()->value('expires_at'), 'stored in UTC');
    }

    #[DataProvider('zones')]
    public function test_an_access_token_issued_in_the_first_pass_works_for_its_hour(string $zone, string $hour): void
    {
        $issued = self::utc($hour) + 30 * 60;
        $client = $this->registerApp('app');
        $this->at($issued);
        $this->host()->signIn(User::fixture('Ada'));
        $token = $this->signInTo($client)['access_token'];

        $this->assertSame(200, $this->userinfoAt($issued + 60, $token), 'a minute after its issue, its expiry in the second pass');
        $this->assertSame(200, $this->userinfoAt($issued + 3599, $token), 'a second before its expiry');
        $this->assertSame(401, $this->userinfoAt($issued + 3600, $token), 'at its expiry');
    }

    #[DataProvider('zones')]
    public function test_a_refresh_token_expires_at_its_moment_across_the_repeated_hour(string $zone, string $hour): void
    {
        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        config()->set('lanyard.refresh_tokens.ttl', 3600);
        $issued = self::utc($hour) + 30 * 60;
        $client = $this->registerApp('app');
        app(Clients::class)->setRefreshTokens($client, true);
        $this->at($issued);
        $this->host()->signIn(User::fixture('Ada'));
        $tokens = $this->redeem($client, $this->codeFor($client))->assertOk()->json();

        $this->at($issued + 15 * 60);
        $refreshed = $this->refresh($client, $tokens['refresh_token'])->assertOk()->json();

        $this->at($issued + 15 * 60 + 3600);
        $this->refresh($client, $refreshed['refresh_token'])->assertBadRequest()->assertJson(['error' => 'invalid_grant']);

        $this->assertSame(gmdate('Y-m-d H:i:s', $issued + 15 * 60 + 3600), RefreshToken::query()->where('used_at', null)->toBase()->value('expires_at'), 'stored in UTC');
        $this->assertSame(gmdate('Y-m-d H:i:s', AuthCode::query()->sole()->expires_at->getTimestamp()), AuthCode::query()->toBase()->value('expires_at'), 'a code\'s expiry is stored in UTC too');
    }

    /**
     * The sweep ended an assignment that expired in the first pass; in the
     * second the person can't sign in to the client again (an authorize
     * request is refused), so nothing they get there goes unswept.
     */
    #[DataProvider('zones')]
    public function test_access_that_expired_in_the_first_pass_stays_ended_in_the_second(string $zone, string $hour): void
    {
        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        $expiry = self::utc($hour) + 30 * 60;
        $this->at($expiry - 40 * 60);
        $client = $this->registerApp('app');
        app(Assignments::class)->setAccess($client, ClientAccess::Assigned, null);
        $ada = User::fixture('Ada');
        $userId = (string) $ada->getAuthIdentifier();
        app(Assignments::class)->assignPerson($client, $ada->email, gmdate('Y-m-d\TH:i:s\Z', $expiry), null);
        $this->host()->signIn($ada);
        $this->signInTo($client);

        $this->at($expiry + 60);
        app(ExpiredAccess::class)->end();

        $this->at($expiry + 41 * 60);
        $this->assertFalse(app(Access::class)->mayUse($userId, $client), '41 minutes after its expiry, in the second pass');
        $this->authorize($client)->assertForbidden();
        $this->assertSame(0, AccessToken::query()->where('revoked', false)->count());
        $this->assertSame(['expires_at' => gmdate('Y-m-d H:i:s', $expiry), 'ended_at' => gmdate('Y-m-d H:i:s', $expiry + 60)], (array) ClientAssignment::query()->toBase()->first(['expires_at', 'ended_at']), 'stored in UTC');
    }

    /**
     * A replaced secret's overlap that ends in the first pass is over in the
     * second: the secret is refused, and the prune forgets it.
     */
    #[DataProvider('zones')]
    public function test_a_replaced_secret_stops_working_when_its_overlap_ends(string $zone, string $hour): void
    {
        $replaced = self::utc($hour);
        $this->at($replaced - 3600);
        $client = $this->registerWithSecret('old-secret-of-at-least-forty-characters-long--');
        $this->at($replaced);
        $client = $this->registerWithSecret('new-secret-of-at-least-forty-characters-long--', $client->id, CarbonInterval::minutes(20));
        $clients = app(Clients::class);

        $this->at($replaced + 20 * 60 - 1);
        $this->assertTrue($clients->authenticates($client->refresh(), 'old-secret-of-at-least-forty-characters-long--'), 'a second before the overlap ends');
        $this->assertSame(0, $clients->forgetExpiredPreviousSecrets());

        $this->at($replaced + 45 * 60);
        $this->assertFalse($clients->authenticates($client->refresh(), 'old-secret-of-at-least-forty-characters-long--'), '25 minutes after, in the second pass');
        $this->assertTrue($clients->authenticates($client, 'new-secret-of-at-least-forty-characters-long--'));
        $this->assertSame(1, $clients->forgetExpiredPreviousSecrets());
    }

    /**
     * An agent's token that expired in the first pass is inactive at
     * introspection in the second, holds nothing a removal would sign out
     * (Revocations::holdersAt()), and no longer lists its agent.
     */
    #[DataProvider('zones')]
    public function test_an_agents_token_that_expired_in_the_first_pass_is_over_everywhere_in_the_second(string $zone, string $hour): void
    {
        $expiry = self::utc($hour) + 20 * 60;
        $this->at($expiry - 3600);
        $owner = $this->registerApp('app', clientCredentials: true);
        app(Resources::class)->set($owner, [self::RESOURCE]);
        $agent = app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'agent',
            redirectUris: ['https://agent.example/callback'],
            scopes: ['openid', 'mcp:use'],
            secret: $this->secretOf('agent'),
            access: ClientAccess::Everyone,
        ));
        $ada = User::fixture('Ada');
        $userId = (string) $ada->getAuthIdentifier();
        $this->host()->signIn($ada);
        $code = $this->authorizeWithResource($agent);
        $token = (string) $this->redeem($agent, $code)->assertOk()->json('access_token');
        $over = fn () => [
            'active' => $this->post(route('lanyard.introspect'), ['token' => $token, 'client_id' => $owner->id, 'client_secret' => $this->secretOf('app')])->json('active'),
            'holders' => app(Revocations::class)->holdersAt($owner)->pluck('user_id')->all(),
            'agents' => array_map(fn (YourAgent $listed) => $listed->clientId, app(YourAgents::class)->of($userId)),
        ];

        $this->at($expiry - 1);
        $this->assertSame(['active' => true, 'holders' => [$userId], 'agents' => [$agent->id]], $over(), 'a second before its expiry');

        $this->at($expiry + 45 * 60);
        $this->assertSame(['active' => false, 'holders' => [], 'agents' => []], $over(), '45 minutes after, in the second pass');
    }

    /**
     * A code's context is forgotten, and codes and tokens purged, by their
     * expiry: none before it, all once it passed in the first pass, though
     * the wall clock shows an earlier time in the second.
     */
    #[DataProvider('zones')]
    public function test_contexts_are_forgotten_and_codes_and_tokens_purged_by_their_expiry(string $zone, string $hour): void
    {
        $expiry = self::utc($hour) + 20 * 60;
        $this->at($expiry - 3600);
        $client = $this->registerApp('app');
        $at = CarbonImmutable::createFromTimestamp($expiry, date_default_timezone_get());
        $row = ['user_id' => 'someone', 'client_id' => $client->id, 'scopes' => ['openid'], 'revoked' => false, 'expires_at' => $at];
        (new AuthCode)->forceFill(['id' => 'the-code', 'context' => '{}', ...$row])->save();
        (new AccessToken)->forceFill(['id' => 'the-token', ...$row])->save();
        (new RefreshToken)->forceFill(['id' => 'the-refresh-token', 'access_token_id' => 'the-token', ...$row])->save();
        $counts = fn () => [AuthCode::query()->whereNotNull('context')->count(), AuthCode::query()->count() + AccessToken::query()->count() + RefreshToken::query()->count()];

        $this->at($expiry - 1);
        app(AuthCodes::class)->forgetExpiredContexts();
        $this->assertSame(0, Artisan::call('lanyard:purge', ['--expired' => true, '--hours' => 0]));
        $this->assertSame([1, 3], $counts(), 'a second before their expiry');

        $this->at($expiry + 45 * 60);
        app(AuthCodes::class)->forgetExpiredContexts();
        $this->assertSame(0, Artisan::call('lanyard:purge', ['--expired' => true, '--hours' => 0]));
        $this->assertSame([0, 0], $counts(), '45 minutes after, in the second pass');
    }

    /**
     * A logout token that failed in the first pass is tried again when its
     * backoff is up, not an hour later: its next attempt is due by UTC.
     */
    #[DataProvider('zones')]
    public function test_a_logout_token_is_tried_again_when_its_backoff_is_up(string $zone, string $hour): void
    {
        config(['queue.default' => 'database', 'queue.failed.database' => config('database.default')]);
        $ended = self::utc($hour) + 30 * 60;
        $this->at($ended - 600);
        $client = $this->registerApp('app');
        $this->host()->signIn(User::fixture('Ada'));
        $this->signInTo($client);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*.example/backchannel' => Http::sequence()->push('down', 503)->push('', 204)]);

        $this->at($ended);
        $this->host()->endTheHostsWay();
        $this->work();
        $this->assertSame('pending', DB::table('lanyard_event_deliveries')->value('status'));
        $this->assertSame(gmdate('Y-m-d H:i:s', $ended), DB::table('lanyard_event_deliveries')->value('created_at'), 'kept in UTC');

        $this->at($ended + 11);
        $this->work();
        $this->assertSame(0, DB::table('lanyard_session_clients')->count(), 'delivered on its second attempt');
    }

    /**
     * An IdP session and its security event that ended in the first pass
     * are pruned once they're as old as the prune keeps them, not an hour
     * before or after; a received SET's jti is forgotten by the same rule.
     */
    #[DataProvider('zones')]
    public function test_ended_sessions_events_and_received_jtis_are_pruned_by_their_age(string $zone, string $hour): void
    {
        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        config(['lanyard.signals.max_age' => 3600]);
        $ended = self::utc($hour) + 30 * 60;
        $this->at($ended - 600);
        $client = $this->registerApp('app');
        $this->host()->signIn(User::fixture('Ada'));
        $this->signInTo($client);
        $sender = (new SignalSender)->forceFill(['issuer' => 'https://sender.example', 'event_types' => [Effects::VERIFICATION]]);
        $sender->save();

        $this->at($ended);
        $this->host()->endTheHostsWay();
        app(ReceivedSignals::class)->receive($sender, ['type' => Effects::VERIFICATION, 'jti' => 'the-jti', 'iat' => $ended, 'userId' => null]);
        $rows = fn () => [DB::table('lanyard_sessions')->count(), DB::table('lanyard_security_events')->count(), DB::table('lanyard_received_signals')->count()];
        $this->assertSame([1, 2, 1], $rows(), 'the session ended and the signal received, each a security event');

        $this->at($ended + 3599);
        $this->assertSame(0, Artisan::call('lanyard:prune', ['--hours' => 1]));
        $this->assertSame([1, 2, 1], $rows(), 'a second before they are an hour old');

        $this->at($ended + 3601);
        $this->assertSame(0, Artisan::call('lanyard:prune', ['--hours' => 1]));
        $this->assertSame([0, 0, 0], $rows(), 'a second after, the wall clock an hour behind in a European zone');
    }

    /** A key retired in the first pass is kept for exactly its retention. */
    #[DataProvider('zones')]
    public function test_a_retired_signing_key_is_dropped_after_its_retention(string $zone, string $hour): void
    {
        config(['lanyard.signing_keys.retired_retention_hours' => 27]);
        $retired = self::utc($hour) + 30 * 60;
        $keys = app(SigningKeys::class);
        $this->at($retired - 600);
        $keys->rotate();
        $first = SigningKey::query()->where('state', SigningKeyState::Current)->sole()->kid;

        $this->at($retired);
        $keys->rotate();
        $this->assertSame(gmdate('Y-m-d H:i:s', $retired), SigningKey::query()->toBase()->where('kid', $first)->value('retired_at'), 'kept in UTC');

        $this->at($retired + 27 * 3600 - 1);
        $keys->rotate();
        $this->assertTrue(SigningKey::query()->whereKey($first)->exists(), 'a second before its retention ends');

        $this->at($retired + 27 * 3600 + 1);
        $keys->rotate();
        $this->assertFalse(SigningKey::query()->whereKey($first)->exists(), 'a second after');
    }

    /** @return array<string, array{string, string}> */
    public static function zones(): array
    {
        return [
            'America/New_York' => ['America/New_York', self::NEW_YORK_HOUR],
            'UTC, on New York\'s date' => ['UTC', self::NEW_YORK_HOUR],
            'Europe/Amsterdam' => ['Europe/Amsterdam', self::EUROPE_HOUR],
            'Europe/London' => ['Europe/London', self::EUROPE_HOUR],
            'UTC, on Europe\'s date' => ['UTC', self::EUROPE_HOUR],
        ];
    }

    /** A UTC time as a Unix time. */
    private static function utc(string $time): int
    {
        return CarbonImmutable::parse($time, 'UTC')->getTimestamp();
    }

    /**
     * Lanyard's clock at a Unix time, in the app's zone as a real clock's
     * now is. Carbon's test now alone won't do: set to a moment in the
     * first pass, it gives the second.
     */
    private function at(int $unix): void
    {
        $this->travelTo(CarbonImmutable::createFromTimestamp($unix, 'UTC'));
        $this->now = $unix;
        $this->assertSame($unix, app(ClockInterface::class)->now()->getTimestamp());
    }

    private function userinfoAt(int $unix, string $token): int
    {
        $this->at($unix);
        $status = $this->withToken($token)->getJson(route('lanyard.userinfo'))->getStatusCode();
        $this->flushHeaders();

        return $status;
    }

    /** One job off the queue, as a worker takes it. */
    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);
    }

    private function registerWithSecret(string $secret, ?string $id = null, ?CarbonInterval $keepPreviousSecretFor = null): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'secretive',
            redirectUris: ['https://secretive.example/callback'],
            clientCredentials: true,
            id: $id,
            secret: $secret,
            keepPreviousSecretFor: $keepPreviousSecretFor,
        ));
    }

    /** The code the authorize endpoint gives the agent for the resource. */
    private function authorizeWithResource(Client $agent): string
    {
        $location = (string) $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $agent->id,
            'redirect_uri' => $agent->redirect_uris[0],
            'scope' => 'openid mcp:use',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', 'a-code-verifier-long-enough-for-rfc-7636-forty-three-at-least', true)),
            'code_challenge_method' => 'S256',
            'resource' => self::RESOURCE,
        ]))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return is_string($query['code'] ?? null) ? $query['code'] : '';
    }

    /** @return TestResponse<Response> */
    private function authorize(Client $client): TestResponse
    {
        return $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid email profile',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', 'a-code-verifier-long-enough-for-rfc-7636-forty-three-at-least', true)),
            'code_challenge_method' => 'S256',
        ]));
    }

    /** @return TestResponse<Response> */
    private function refresh(Client $client, string $refreshToken): TestResponse
    {
        return $this->post(route('lanyard.token'), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
        ]);
    }
}
