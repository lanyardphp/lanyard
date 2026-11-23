<?php

namespace Tests\Feature\Oidc;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Lanyard\SecurityEvents\SendLogoutToken;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Back-channel logout through a real queue (the database driver, worked one
 * job at a time). A client is owed its logout token until it takes it: a
 * network error, a 5xx, a 408 or a 429 is tried again later with the same
 * jti, any 2xx delivers it, and anything else is a refusal that isn't tried
 * again. The sweep sends again what the queue lost.
 */
class LogoutDeliveryTest extends OidcTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);

        $this->signedIn()->exchange($this->codeFor())->assertOk();
    }

    /** @return array<string, array{int}> */
    public static function successes(): array
    {
        return ['200' => [200], '202' => [202], '204' => [204]];
    }

    /** @return array<string, array{int}> */
    public static function refusals(): array
    {
        return ['302' => [302], '400' => [400], '401' => [401]];
    }

    /** @return array<string, array{int, int}> a "not now" answer, then the answer to the next attempt */
    public static function notNow(): array
    {
        return ['429 then 204' => [429, 204], '408 then 200' => [408, 200]];
    }

    #[DataProvider('successes')]
    public function test_any_2xx_delivers_it(int $status)
    {
        $this->clientAnswers(Http::response('', $status));

        $this->signOut();
        $this->work();

        $this->assertDelivered();
        Http::assertSentCount(1);
    }

    public function test_a_network_error_is_tried_again_with_the_same_jti()
    {
        $this->clientAnswers(Http::sequence()->pushFailedConnection()->push('', 204));

        $this->signOut();
        $this->work();
        $this->assertPending();

        $this->travel(10)->seconds();
        $this->work();

        $this->assertDelivered();
        $this->assertSentOneJti(times: 2);
    }

    public function test_a_server_error_is_tried_again_with_the_same_jti()
    {
        $this->clientAnswers(Http::sequence()->push('down', 503)->push('', 200));

        $this->signOut();
        $this->work();
        $this->assertPending();

        $this->travel(10)->seconds();
        $this->work();

        $this->assertDelivered();
        $this->assertSentOneJti(times: 2);
    }

    #[DataProvider('notNow')]
    public function test_a_rate_limit_or_a_timeout_is_tried_again_with_the_same_jti(int $notNow, int $then)
    {
        $this->clientAnswers(Http::sequence()->push('', $notNow)->push('', $then));

        $this->signOut();
        $this->work();
        $this->assertPending();

        $this->travel(10)->seconds();
        $this->work();

        $this->assertDelivered();
        $this->assertSentOneJti(times: 2);
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_fails_without_another_try(int $status)
    {
        $this->clientAnswers(Http::response('', $status, $status === 302 ? ['Location' => 'http://evil.test/'] : []));

        $this->signOut();
        $this->work();

        $this->assertFailedWith("status code {$status}");
        $this->assertSame(1, DB::table('failed_jobs')->count());

        $this->travel(1)->day();
        $this->work();
        $this->artisan('lanyard:sweep')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertNotSent(fn (HttpRequest $request) => str_starts_with($request->url(), 'http://evil.test'));
    }

    public function test_outside_local_and_testing_nothing_is_sent_once_the_connection_turns_out_to_reach_a_special_use_address()
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) parse_url('tcp://'.stream_socket_get_name($listener, false), PHP_URL_PORT);
        // Registered as a public host, which has come to resolve to this machine since.
        $this->client->forceFill(['backchannel_logout_uri' => "http://localhost:{$port}/backchannel"])->save();
        $this->signOut();

        $this->app->detectEnvironment(fn () => 'production');
        $this->work();

        $this->assertFailedWith('127.0.0.1');
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $connection = stream_socket_accept($listener, 1);
        $this->assertNotFalse($connection, 'curl never connected');
        stream_set_timeout($connection, 1);
        $this->assertSame('', stream_get_contents($connection), 'The logout token was sent');

        $this->travel(1)->day();
        $this->work();
        $this->artisan('lanyard:sweep')->assertSuccessful();
        $this->assertFalse(@stream_socket_accept($listener, 0.2), 'Tried again');
    }

    public function test_it_fails_once_every_attempt_failed()
    {
        $this->clientAnswers(Http::response('down', 503));

        $this->signOut();
        foreach ([10, 60, 300, 900] as $backoff) {
            $this->work();
            $this->assertPending();
            $this->travel($backoff)->seconds();
        }
        $this->work();

        $this->assertFailedWith('status code 503');
        $this->assertSentOneJti(times: SendLogoutToken::ATTEMPTS);

        $this->travel(1)->day();
        $this->work();
        $this->artisan('lanyard:sweep')->assertSuccessful();

        Http::assertSentCount(SendLogoutToken::ATTEMPTS);
    }

    public function test_a_second_copy_of_the_job_sends_nothing_more()
    {
        $this->clientAnswers(Http::response('', 200));

        $this->signOut();
        Bus::dispatch(new SendLogoutToken($this->delivery()->id, now()->addHours(3)->toDateTimeImmutable()));
        $this->work();
        $this->work();

        $this->assertDelivered();
        Http::assertSentCount(1);
    }

    public function test_two_copies_of_the_job_at_once_take_one_attempt()
    {
        $this->clientAnswers(Http::response('down', 503));
        $this->signOut();
        $id = $this->delivery()->id;
        DB::table('jobs')->delete();

        // The other copy runs its attempt just after this one read the row.
        $raced = false;
        DB::listen(function (QueryExecuted $query) use (&$raced, $id) {
            if ($raced || ! preg_match('/^select\b.*\blanyard_session_clients\b/is', $query->sql)) {
                return;
            }

            $raced = true;
            rescue(fn () => Bus::dispatchSync(new SendLogoutToken($id, now()->addHours(3)->toDateTimeImmutable())), report: false);
        });

        Bus::dispatchSync(new SendLogoutToken($id, now()->addHours(3)->toDateTimeImmutable()));

        $this->assertTrue($raced);
        $this->assertSame(1, $this->delivery()->attempts);
        Http::assertSentCount(1);
    }

    public function test_a_client_that_takes_no_logout_tokens_any_more_is_owed_none()
    {
        $this->clientAnswers(Http::response('', 200));
        $this->client->forceFill(['backchannel_logout_uri' => null])->save();

        $this->signOut();
        $this->work();

        $this->assertDelivered();
        Http::assertNothingSent();
    }

    public function test_the_sweep_leaves_a_retry_to_the_queue_while_it_holds_one()
    {
        $this->clientAnswers(Http::response('down', 503));

        $this->signOut();
        $this->work();
        $this->travel(15)->minutes();
        $this->artisan('lanyard:sweep')->assertSuccessful();

        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_the_sweep_sends_again_what_the_queue_lost()
    {
        $this->clientAnswers(Http::sequence()->push('down', 503)->push('', 204));

        $this->signOut();
        $this->work();
        DB::table('jobs')->delete();

        $this->travel(20)->minutes();
        $this->artisan('lanyard:sweep')->assertSuccessful();
        $this->work();

        $this->assertDelivered();
        $this->assertSentOneJti(times: 2);
    }

    public function test_under_the_sync_queue_the_sweep_tries_again_a_bounded_number_of_times()
    {
        config(['queue.default' => 'sync']);
        $this->clientAnswers(Http::response('down', 503));

        $this->signOut();
        $this->artisan('lanyard:sweep')->assertSuccessful();
        Http::assertSentCount(1);

        for ($sweeps = 1; $sweeps <= SendLogoutToken::ATTEMPTS + 1; $sweeps++) {
            $this->travel(20)->minutes();
            $this->artisan('lanyard:sweep')->assertSuccessful();
        }

        $this->assertFailedWith('status code 503');
        $this->assertSentOneJti(times: SendLogoutToken::ATTEMPTS);
    }

    public function test_the_sweep_fails_a_delivery_whose_last_attempt_never_finished()
    {
        $this->clientAnswers(Http::response('', 200));

        $this->signOut();
        // As a worker that died during the last attempt leaves it. A copy of
        // the job still queued gets no attempt beyond the last.
        DB::table('lanyard_event_deliveries')->update(['attempts' => SendLogoutToken::ATTEMPTS]);
        $this->work();
        $this->assertPending();

        $this->travel(20)->minutes();
        $this->artisan('lanyard:sweep')->assertSuccessful();

        $this->assertFailedWith('never finished');
        Http::assertNothingSent();
    }

    public function test_the_sweep_runs_every_minute_one_at_a_time_on_one_server()
    {
        $sweep = collect(app(Schedule::class)->events())->first(fn (Event $event) => str_contains((string) $event->command, 'lanyard:sweep'));

        $this->assertNotNull($sweep);
        $this->assertSame('* * * * *', $sweep->expression);
        $this->assertTrue($sweep->withoutOverlapping);
        $this->assertTrue($sweep->onOneServer);
        // A scheduler killed mid-sweep leaves its lock behind: for minutes, not Laravel's default day.
        $this->assertSame(10, $sweep->expiresAt);
    }

    private function clientAnswers(mixed $answer): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake(['a.test/*' => $answer]);
    }

    private function signOut(): void
    {
        $this->post(route('logout'))->assertRedirect('/');
    }

    /** One job off the queue, as a worker takes it. */
    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);
    }

    private function delivery(): object
    {
        return DB::table('lanyard_event_deliveries')->sole();
    }

    private function assertDelivered(): void
    {
        $this->assertSame(0, DB::table('lanyard_session_clients')->count());
    }

    private function assertPending(): void
    {
        $this->assertSame('pending', $this->delivery()->status);
    }

    private function assertFailedWith(string $error): void
    {
        $delivery = $this->delivery();

        $this->assertSame('failed', $delivery->status);
        $this->assertStringContainsString($error, $delivery->last_error);
    }

    /** Every logout token sent was the same delivery: the same jti, this many times. */
    private function assertSentOneJti(int $times): void
    {
        $jtis = collect(Http::recorded())->map(function (array $sent) {
            [, $payload] = explode('.', $sent[0]['logout_token']);

            return json_decode(base64_decode(strtr($payload, '-_', '+/')), true)['jti'];
        });

        $this->assertCount($times, $jtis);
        $this->assertCount(1, $jtis->unique());
        $this->assertNotEmpty($jtis->first());
    }
}
