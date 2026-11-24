<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Lanyard\Access\Access;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\ExpiredAccess;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Clients\Clients;
use Lanyard\Models\AccessToken;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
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

    /** Amsterdam goes back at 2026-10-25 01:00 UTC (03:00 CEST to 02:00 CET). */
    private const string AMSTERDAM_HOUR = '2026-10-25 00:00:00';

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
        $expiry = strtotime("{$hour} UTC") + 20 * 60;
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
        $issued = strtotime("{$hour} UTC") + 30 * 60;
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
        $issued = strtotime("{$hour} UTC") + 30 * 60;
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
        $expiry = strtotime("{$hour} UTC") + 30 * 60;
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

    /** @return array<string, array{string, string}> */
    public static function zones(): array
    {
        return [
            'America/New_York' => ['America/New_York', self::NEW_YORK_HOUR],
            'UTC, on New York\'s date' => ['UTC', self::NEW_YORK_HOUR],
            'Europe/Amsterdam' => ['Europe/Amsterdam', self::AMSTERDAM_HOUR],
            'UTC, on Amsterdam\'s date' => ['UTC', self::AMSTERDAM_HOUR],
        ];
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
