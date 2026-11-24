<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonInterface;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Lanyard\Events\LogoutDelivered;
use Lanyard\Events\LogoutFailed;
use Lanyard\Models\Client;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\SecurityEvents\SendLogoutToken;
use Lanyard\Subjects\Subjects;
use Lanyard\Tests\AnswersOverTheWire;
use Lanyard\Tests\DeliversLogoutTokens;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * A client is owed its logout token until it takes it: a network error, a
 * 5xx, a 408 or a 429 is tried again later with the same jti (later still
 * when Retry-After asks, up to the longest backoff), any 2xx delivers it,
 * and anything else is a refusal that isn't tried again. The sweep sends
 * again what the queue lost. Both kinds of security event deliver the same
 * way.
 */
final class LogoutDeliveryTest extends TestCase
{
    use AnswersOverTheWire;
    use DeliversLogoutTokens;

    private Client $client;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([LogoutDelivered::class, LogoutFailed::class]);
        $this->client = $this->registerApp('app');
        $this->user = User::fixture();
        $this->host()->signIn($this->user);
        $this->signInTo($this->client);
    }

    /** @return array<int, array{int}> */
    public static function successes(): array
    {
        return ['200' => [200], '202' => [202], '204' => [204]];
    }

    /** @return array<int, array{int}> */
    public static function refusals(): array
    {
        return ['302' => [302], '400' => [400], '401' => [401]];
    }

    /** @return array<string, array{int, int}> a "not now" answer, then the answer to the next attempt */
    public static function notNow(): array
    {
        return ['429 then 204' => [429, 204], '408 then 200' => [408, 200]];
    }

    /** @return array<int, array{int}> */
    public static function triedAgain(): array
    {
        return ['503' => [503], '429' => [429]];
    }

    /** @return array<string, array{string}> a date that isn't one, even a future one, asks for nothing */
    public static function retryAftersAskingForNoWait(): array
    {
        return [
            'a word' => ['soon'],
            'negative seconds' => ['-120'],
            'a date gone by' => ['Sun, 06 Nov 1994 08:49:37 GMT'],
            'a weekday the date isn\'t' => ['Mon, 06 Nov 2099 08:49:37 GMT'],
            'a day February doesn\'t have' => ['Tue, 31 Feb 2099 08:49:37 GMT'],
            'an hour no day has' => ['Fri, 06 Nov 2099 25:00:00 GMT'],
        ];
    }

    /** @return array<string, array{int, class-string<LogoutDelivered|LogoutFailed>}> what the client answers, and the event for it */
    public static function outcomes(): array
    {
        return ['delivered' => [204, LogoutDelivered::class], 'given up on' => [400, LogoutFailed::class]];
    }

    /** For a host's log (lanyard/keyring writes it as the person's). */
    #[DataProvider('outcomes')]
    public function test_the_outcome_names_whose_session_it_was(int $status, string $outcome): void
    {
        $this->clientsAnswer(Http::response('', $status));

        $this->host()->endTheHostsWay();
        $this->work();

        Event::assertDispatched($outcome, fn (LogoutDelivered|LogoutFailed $event) => $event->userId === (string) $this->user->getKey());
    }

    /** A force delete forgets them (ForgetDeletedUsers), and a delivery it leaves behind names nobody. */
    #[DataProvider('outcomes')]
    public function test_once_the_person_is_forgotten_the_outcome_names_nobody(int $status, string $outcome): void
    {
        $this->clientsAnswer(Http::response('', $status));
        app(Subjects::class)->forget((string) $this->user->getKey());

        $this->host()->endTheHostsWay();
        $this->work();

        Event::assertDispatched($outcome, fn (LogoutDelivered|LogoutFailed $event) => $event->userId === null);
    }

    /** The starter's test clock runs Laravel's ahead with a closure, which no queued job may carry along. */
    public function test_it_is_queued_and_delivered_on_a_clock_running_ahead(): void
    {
        Carbon::setTestNow(fn (CarbonInterface $now) => $now->addSeconds(90));
        $this->clientsAnswer(Http::response('', 204));

        $this->host()->endTheHostsWay();
        $this->work();

        $this->assertDelivered();
        Http::assertSentCount(1);
    }

    /** By time, not tries: the breaker's waits are releases, and the worker's --tries would count each one. */
    public function test_each_copy_of_the_job_is_tried_for_three_hours_from_its_dispatch(): void
    {
        Bus::fake([SendLogoutToken::class]);
        $this->travelTo(Carbon::parse('2031-02-03 04:05:06'));

        $this->host()->endTheHostsWay();

        Bus::assertDispatched(SendLogoutToken::class, fn (SendLogoutToken $job) => (new SyncQueue)->getJobExpiration($job) === Carbon::parse('2031-02-03 07:05:06')->getTimestamp());
    }

    #[DataProvider('successes')]
    public function test_any_2xx_delivers_it(int $status): void
    {
        $this->clientsAnswer(Http::response('', $status));

        $this->host()->endTheHostsWay();
        $this->work();

        $this->assertDelivered();
        Http::assertSentCount(1);
        Event::assertDispatched(fn (LogoutDelivered $event) => [$event->clientId, $event->securityEventId] === [$this->client->id, $this->eventId()]);
        Event::assertNotDispatched(LogoutFailed::class);
    }

    public function test_a_network_error_is_tried_again_with_the_same_jti(): void
    {
        $this->clientsAnswer(Http::sequence()->pushFailedConnection()->push('', 204));

        $this->host()->endTheHostsWay();
        $this->work();
        $this->assertPending();

        $this->travel(10)->seconds();
        $this->work();

        $this->assertDelivered();
        $this->assertSentOneJti(times: 2);
    }

    public function test_a_server_error_is_tried_again_with_the_same_jti(): void
    {
        $this->clientsAnswer(Http::sequence()->push('down', 503)->push('', 200));

        $this->host()->endTheHostsWay();
        $this->work();
        $this->assertPending();

        $this->travel(10)->seconds();
        $this->work();

        $this->assertDelivered();
        $this->assertSentOneJti(times: 2);
    }

    #[DataProvider('notNow')]
    public function test_a_rate_limit_or_a_timeout_is_tried_again_with_the_same_jti(int $notNow, int $then): void
    {
        $this->clientsAnswer(Http::sequence()->push('', $notNow)->push('', $then));

        $this->host()->endTheHostsWay();
        $this->work();
        $this->assertPending();

        $this->travel(10)->seconds();
        $this->work();

        $this->assertDelivered();
        $this->assertSentOneJti(times: 2);
        Event::assertNotDispatched(LogoutFailed::class);
    }

    #[DataProvider('triedAgain')]
    public function test_the_next_attempt_waits_as_many_seconds_as_retry_after_asks(int $status): void
    {
        $this->freezeSecond();
        $this->clientsAnswer(Http::sequence()->push('', $status, ['Retry-After' => '120'])->push('', 204));

        $this->host()->endTheHostsWay();
        $this->work();

        $this->travel(119)->seconds();
        $this->work();
        Http::assertSentCount(1);

        $this->travel(1)->seconds();
        $this->work();
        $this->assertDelivered();
        $this->assertSentOneJti(times: 2);
    }

    public function test_the_next_attempt_waits_until_the_date_retry_after_names(): void
    {
        $this->freezeSecond();
        $this->clientsAnswer(Http::sequence()->push('', 429, ['Retry-After' => now()->addMinutes(5)->toRfc7231String()])->push('', 204));

        $this->host()->endTheHostsWay();
        $this->work();

        $this->travel(299)->seconds();
        $this->work();
        Http::assertSentCount(1);

        $this->travel(1)->seconds();
        $this->work();
        $this->assertDelivered();
    }

    #[DataProvider('retryAftersAskingForNoWait')]
    public function test_a_retry_after_asking_for_no_wait_leaves_the_backoff(string $retryAfter): void
    {
        $this->freezeSecond();
        $this->clientsAnswer(Http::sequence()->push('', 429, ['Retry-After' => $retryAfter])->push('', 204));

        $this->host()->endTheHostsWay();
        $this->work();

        $this->travel(9)->seconds();
        $this->work();
        Http::assertSentCount(1);

        $this->travel(1)->seconds();
        $this->work();
        $this->assertDelivered();
    }

    public function test_retry_after_parks_a_delivery_no_longer_than_the_longest_backoff(): void
    {
        $this->freezeSecond();
        $this->clientsAnswer(Http::sequence()->push('', 429, ['Retry-After' => (string) (10 * 24 * 3600)])->push('', 204));

        $this->host()->endTheHostsWay();
        $this->work();

        $this->travel(15)->minutes();
        $this->sweep();
        $this->assertSame(1, DB::table('jobs')->count(), 'The sweep leaves the retry to the queue.');
        $this->work();

        $this->assertDelivered();
        $this->assertSentOneJti(times: 2);
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_fails_without_another_try(int $status): void
    {
        $this->clientsAnswer(Http::response('', $status, $status === 302 ? ['Location' => 'https://evil.test/'] : []));

        $this->host()->endTheHostsWay();
        $this->work();

        $this->assertFailedWith("status code {$status}");
        $this->assertSame(1, DB::table('failed_jobs')->count());
        Event::assertDispatchedTimes(LogoutFailed::class, 1);
        Event::assertDispatched(fn (LogoutFailed $event) => $event->clientId === $this->client->id && str_contains($event->error, "status code {$status}"));

        $this->travel(1)->day();
        $this->work();
        $this->sweep();

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://evil.test'));
    }

    public function test_outside_local_and_testing_nothing_is_sent_once_the_connection_turns_out_to_reach_a_special_use_address(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($listener);
        $port = (int) parse_url('tcp://'.stream_socket_get_name($listener, false), PHP_URL_PORT);
        // Registered as a public host, which has come to resolve to this machine since.
        $this->client->forceFill(['backchannel_logout_uri' => "http://localhost:{$port}/backchannel"])->save();
        Http::allowStrayRequests();
        $this->host()->endTheHostsWay();

        $this->app?->detectEnvironment(fn () => 'production');
        $this->work();

        $this->assertFailedWith('127.0.0.1');
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $connection = stream_socket_accept($listener, 1);
        $this->assertNotFalse($connection, 'curl never connected');
        stream_set_timeout($connection, 1);
        $this->assertSame('', stream_get_contents($connection), 'The logout token was sent');

        $this->travel(1)->day();
        $this->work();
        $this->sweep();
        $this->assertFalse(@stream_socket_accept($listener, 0.2), 'Tried again');
    }

    /** @return array<string, array{string, string}> what a client answers, raw, and the delivery's status after it */
    public static function bigAnswers(): array
    {
        return [
            'a 200 over the limit' => [self::rawAnswer('200 OK', str_repeat('x', 1 << 20)), 'delivered'],
            'a 200 over the limit, its size unannounced' => [self::chunkedAnswer('200 OK', str_repeat('x', 1 << 20)), 'delivered'],
            'a refusal over the limit, its size unannounced' => [self::chunkedAnswer('400 Bad Request', '{"error":"'.str_repeat('x', 1 << 20).'"}'), 'failed'],
            'a compressed 200' => [self::rawAnswer('200 OK', (string) gzencode(str_repeat(' ', 1 << 20), 9), "Content-Encoding: gzip\r\n"), 'delivered'],
            'a refusal over the limit' => [self::rawAnswer('400 Bad Request', '{"error":"'.str_repeat('x', 1 << 20).'"}'), 'failed'],
            'a 503 over the limit' => [self::rawAnswer('503 Service Unavailable', str_repeat('<p>down</p>', 1000)), 'pending'],
        ];
    }

    #[DataProvider('bigAnswers')]
    public function test_a_clients_answer_past_4_kb_as_sent_is_cut_off_and_counts_by_its_status_alone(string $raw, string $status): void
    {
        [$server, $port] = $this->answeringOnce($raw);
        $this->client->forceFill(['backchannel_logout_uri' => "http://127.0.0.1:{$port}/backchannel"])->save();
        $sizes = [];
        $this->recordBufferedSizes($sizes);
        $this->host()->endTheHostsWay();

        $this->work();
        proc_close($server);

        $status === 'delivered' ? $this->assertDelivered() : $this->assertSame($status, $this->delivery()->status);
        $this->assertStringNotContainsString('xxx', (string) DB::table('lanyard_event_deliveries')->value('last_error'), 'What was read of an answer over the limit was recorded');
        foreach ($sizes as $size) {
            $this->assertLessThanOrEqual(SendLogoutToken::MAX_ANSWER_BYTES, $size, 'More of the answer was read than the limit');
        }
    }

    #[DataProvider('triedAgain')]
    public function test_it_fails_once_every_attempt_failed(int $status): void
    {
        $this->clientsAnswer(Http::response('down', $status));

        $this->host()->endTheHostsWay();
        foreach ([10, 60, 300, 900] as $backoff) {
            $this->work();
            $this->assertPending();
            $this->travel($backoff)->seconds();
        }
        $this->work();

        $this->assertFailedWith("status code {$status}");
        $this->assertSentOneJti(times: SendLogoutToken::ATTEMPTS);
        Event::assertDispatchedTimes(LogoutFailed::class, 1);
        $this->assertStringContainsString(
            'lanyard:deliveries '.$this->delivery()->id.' --retry',
            (string) DB::table('failed_jobs')->value('exception'),
            'The failed job says how to send it again.',
        );

        $this->travel(1)->day();
        $this->work();
        $this->sweep();

        Http::assertSentCount(SendLogoutToken::ATTEMPTS);
    }

    public function test_a_second_copy_of_the_job_sends_nothing_more(): void
    {
        $this->clientsAnswer(Http::response('', 200));

        $this->host()->endTheHostsWay();
        Bus::dispatch(new SendLogoutToken($this->delivery()->id, now()->addHours(3)->toDateTimeImmutable()));
        $this->work();
        $this->work();

        $this->assertDelivered();
        Http::assertSentCount(1);
        Event::assertDispatchedTimes(LogoutDelivered::class, 1);
    }

    public function test_two_copies_of_the_job_at_once_take_one_attempt(): void
    {
        $this->clientsAnswer(Http::response('down', 503));
        $this->host()->endTheHostsWay();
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
        $this->assertSame(1, (int) $this->delivery()->attempts);
        Http::assertSentCount(1);
    }

    public function test_a_client_that_takes_no_logout_tokens_any_more_is_owed_none(): void
    {
        $this->clientsAnswer(Http::response('', 200));
        $this->client->forceFill(['backchannel_logout_uri' => null])->save();

        $this->host()->endTheHostsWay();
        $this->work();

        $this->assertDelivered();
        Http::assertNothingSent();
    }

    public function test_access_removed_is_delivered_the_same_way(): void
    {
        $this->clientsAnswer(Http::sequence()->push('down', 503)->push('', 204));

        app(SecurityEvents::class)->accessRemoved((string) $this->user->id, $this->client);
        $this->work();
        $this->assertPending();

        $this->travel(10)->seconds();
        $this->work();

        $this->assertDelivered();
        $this->assertSentOneJti(times: 2);
        $event = DB::table('lanyard_security_events')->sole();
        $this->assertSame([SecurityEvents::ACCESS_REMOVED, SecurityEvents::GRANT_TARGET], [$event->type, $event->target_type]);
        Event::assertDispatched(fn (LogoutDelivered $delivered) => $delivered->securityEventId === $event->id);
    }

    public function test_the_sweep_leaves_a_retry_to_the_queue_while_it_holds_one(): void
    {
        $this->clientsAnswer(Http::response('down', 503));

        $this->host()->endTheHostsWay();
        $this->work();
        $this->travel(15)->minutes();
        $this->sweep();

        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_the_sweep_sends_again_what_the_queue_lost(): void
    {
        $this->clientsAnswer(Http::sequence()->push('down', 503)->push('', 204));

        $this->host()->endTheHostsWay();
        $this->work();
        DB::table('jobs')->delete();

        $this->travel(20)->minutes();
        $this->sweep();
        $this->work();

        $this->assertDelivered();
        $this->assertSentOneJti(times: 2);
    }

    public function test_a_copy_of_the_job_that_isnt_due_sends_nothing_so_the_backoff_holds(): void
    {
        $this->clientsAnswer(Http::response('down', 503));
        $this->host()->endTheHostsWay();
        $this->work();

        // The workers lag: the sweep sends again what the queue still holds.
        $this->travel(21)->minutes();
        $this->sweep();
        $this->assertSame(2, DB::table('jobs')->count(), 'The released copy and the sweep\'s.');
        $this->work();
        $this->work();
        $this->assertSentOneJti(times: 2);
        $this->assertSame(1, DB::table('jobs')->count(), 'The other copy wasn\'t due and sent nothing.');

        $this->travel(59)->seconds();
        $this->work();
        $this->assertSentOneJti(times: 2);
        $this->travel(1)->seconds();
        $this->work();
        $this->assertSentOneJti(times: 3);
    }

    public function test_under_the_sync_queue_the_sweep_tries_again_a_bounded_number_of_times(): void
    {
        config(['queue.default' => 'sync']);
        $this->clientsAnswer(Http::response('down', 503));

        $this->host()->endTheHostsWay();
        $this->sweep();
        Http::assertSentCount(1);

        for ($sweeps = 1; $sweeps <= SendLogoutToken::ATTEMPTS + 1; $sweeps++) {
            $this->travel(20)->minutes();
            $this->sweep();
        }

        $this->assertFailedWith('status code 503');
        $this->assertSentOneJti(times: SendLogoutToken::ATTEMPTS);
    }

    public function test_the_sweep_fails_a_delivery_whose_last_attempt_never_finished(): void
    {
        $this->clientsAnswer(Http::response('', 200));

        $this->host()->endTheHostsWay();
        // As a worker that died during the last attempt leaves it. A copy of
        // the job still queued gets no attempt beyond the last.
        DB::table('lanyard_event_deliveries')->update(['attempts' => SendLogoutToken::ATTEMPTS]);
        $this->work();
        $this->assertPending();

        $this->travel(20)->minutes();
        $this->sweep();

        $this->assertFailedWith('never finished');
        Http::assertNothingSent();
        Event::assertDispatched(fn (LogoutFailed $event) => $event->clientId === $this->client->id && str_contains($event->error, 'never finished'));
    }

    public function test_the_sweep_runs_every_minute_one_at_a_time_on_one_server(): void
    {
        $sweep = collect(app(Schedule::class)->events())->first(fn (ScheduledEvent $event) => str_contains((string) $event->command, 'lanyard:sweep'));

        $this->assertNotNull($sweep);
        $this->assertSame('* * * * *', $sweep->expression);
        $this->assertTrue($sweep->withoutOverlapping);
        $this->assertTrue($sweep->onOneServer);
        $this->assertSame(10, $sweep->expiresAt);
    }

    public function test_deliveries_go_to_the_queue_lanyard_is_given_and_only_there(): void
    {
        config(['lanyard.queue.name' => 'lanyard']);
        $this->clientsAnswer(Http::response('down', 503));

        $this->host()->endTheHostsWay();
        $this->work();
        Http::assertNothingSent();

        $this->work('lanyard');
        DB::table('jobs')->delete();
        $this->travel(20)->minutes();
        $this->sweep();

        Http::assertSentCount(1);
        $this->assertSame(['lanyard'], DB::table('jobs')->pluck('queue')->all(), 'The sweep sends again on the same queue.');
    }

    private function eventId(): string
    {
        return (string) DB::table('lanyard_security_events')->value('id');
    }

    private function delivery(): stdClass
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
        $jtis = $this->sentJtis();

        $this->assertCount($times, $jtis);
        $this->assertCount(1, array_unique($jtis));
    }
}
