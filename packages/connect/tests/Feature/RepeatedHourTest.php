<?php

namespace Lanyard\Connect\Tests\Feature;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Lanyard\Connect\Providers;
use Lanyard\Connect\SsoSessions;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sessions begun before a logout or a security event end, and newer ones
 * stay, in an app whose app.timezone has daylight saving, across the hour
 * its clocks repeat in autumn: created_at is kept in UTC (SsoSessions), so
 * Europe/London behaves as UTC does, the control. The clock is pinned by
 * Unix time, as a real clock's now is: a wall-clock time in the repeated
 * hour names two moments.
 */
class RepeatedHourTest extends TestCase
{
    /** 2026-10-25 00:50:00 UTC, 01:50 BST: the first pass of London's repeated hour. */
    private const int FIRST_PASS = 1792889400;

    /** 2026-10-25 01:00:00 UTC, 01:00 GMT: the second pass begins. */
    private const int SECOND_PASS = 1792890000;

    /** The clock, a Unix time (at()). */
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

    /** The zone of the data set this test runs with, as an app's config would set it before Laravel boots. */
    protected function getApplicationTimezone($app)
    {
        $app['config']->set('app.timezone', $this->providedData()[0]);

        return $this->providedData()[0];
    }

    #[Test]
    #[DataProvider('zones')]
    public function a_logout_token_20_minutes_after_a_sign_in_in_the_first_pass_ends_it(string $zone): void
    {
        $this->assertSame($zone, date_default_timezone_get());
        $idp = new FakeIdp;
        $this->signInAt($idp, self::FIRST_PASS);
        $iat = $this->at(self::FIRST_PASS + 20 * 60);

        $this->postLogoutToken($idp->logoutToken(['iat' => $iat, 'exp' => $iat + 120]))->assertOk();

        $this->assertSame(0, DB::table('sso_sessions')->count());
        $this->get('/private')->assertRedirect(route('login'));
    }

    #[Test]
    #[DataProvider('zones')]
    public function a_session_revoked_set_20_minutes_after_a_sign_in_in_the_first_pass_ends_it(string $zone): void
    {
        $idp = new FakeIdp;
        $this->signInAt($idp, self::FIRST_PASS);
        $iat = $this->at(self::FIRST_PASS + 20 * 60);

        $set = $idp->securityEvent(['iat' => $iat, 'events' => ['https://schemas.openid.net/secevent/caep/event-type/session-revoked' => ['event_timestamp' => $iat]]]);
        $this->call('POST', '/api/ssf/events', server: ['CONTENT_TYPE' => 'application/secevent+jwt', 'HTTP_ACCEPT' => 'application/json'], content: $set)->assertStatus(202);

        $this->assertSame(0, DB::table('sso_sessions')->count());
        $this->get('/private')->assertRedirect(route('login'));
    }

    #[Test]
    #[DataProvider('zones')]
    public function a_late_logout_token_leaves_a_sign_in_in_the_second_pass_that_began_after_it(string $zone): void
    {
        $idp = new FakeIdp;
        $this->signInAt($idp, self::SECOND_PASS);
        $this->at(self::SECOND_PASS + 60);
        $iat = self::SECOND_PASS - 5 * 60;

        $this->postLogoutToken($idp->logoutToken(['iat' => $iat, 'exp' => self::SECOND_PASS + 180]))->assertOk();

        $this->assertSame(1, DB::table('sso_sessions')->count());
        $this->get('/private')->assertOk()->assertSee('Private');
        $this->assertSame(gmdate('Y-m-d H:i:s', self::SECOND_PASS), DB::table('sso_sessions')->value('created_at'), 'kept in UTC');
    }

    #[Test]
    #[DataProvider('zones')]
    public function an_assurance_fall_counts_for_a_sign_in_before_it_and_not_for_one_after(string $zone): void
    {
        $idp = new FakeIdp;
        $this->signInAt($idp, self::SECOND_PASS);
        $this->at(self::SECOND_PASS + 60);
        $sessions = app(SsoSessions::class);
        $provider = app(Providers::class)->named();

        $sessions->forgetStepUp($provider, 'pairwise-sub-1', 'idp-session-1', self::SECOND_PASS - 5 * 60);
        $this->assertNull(DB::table('sso_sessions')->value('step_up_lapsed_at'), 'a fall in the first pass, before the sign in');

        $sessions->forgetStepUp($provider, 'pairwise-sub-1', 'idp-session-1', self::SECOND_PASS + 30);
        $this->assertSame(self::SECOND_PASS + 30, (int) DB::table('sso_sessions')->value('step_up_lapsed_at'), 'a fall after it');
    }

    #[Test]
    #[DataProvider('zones')]
    public function a_row_is_pruned_once_it_is_older_than_the_session_lifetime(string $zone): void
    {
        config(['session.lifetime' => 30]);
        DB::table('sso_sessions')->insert(['sid' => 'gone', 'session_id' => 'ended-on-its-own', 'created_at' => gmdate('Y-m-d H:i:s', self::FIRST_PASS)]);

        $this->at(self::FIRST_PASS + 30 * 60 - 1);
        $this->assertSame(0, app(SsoSessions::class)->pruneEnded(), 'a second before it is as old as the lifetime');

        $this->at(self::FIRST_PASS + 30 * 60 + 1);
        $this->assertSame(1, app(SsoSessions::class)->pruneEnded(), 'a second after, in the second pass');
    }

    /** @return array<string, array{string}> */
    public static function zones(): array
    {
        return ['Europe/London' => ['Europe/London'], 'UTC' => ['UTC']];
    }

    private function at(int $unix): int
    {
        $this->now = $unix;
        $this->assertSame($unix, app(ClockInterface::class)->now()->getTimestamp());

        return $unix;
    }

    /** @return TestResponse<Response> */
    private function signInAt(FakeIdp $idp, int $unix): TestResponse
    {
        $at = $this->at($unix);
        $response = $this->signIn($idp, ['iat' => $at, 'exp' => $at + 300, 'auth_time' => $at - 10])->assertRedirect('/');
        $this->get('/private')->assertOk();

        return $response;
    }
}
