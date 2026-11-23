<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\Security\Secrets;
use Lanyard\SecurityEvents\PushSecurityEvent;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\SecurityEvents\SsfDeliveries;
use Lanyard\SecurityEvents\Streams;
use Lanyard\SecurityEvents\ThrottlePerClient;
use Lanyard\Signing\SigningKeys;
use Lanyard\Tests\DeliversLogoutTokens;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * The SSF transmitter's deliveries (handoff 4, B2): one SET per event and
 * stream, signed once and sent as the same bytes on every attempt, pushed
 * (RFC 8935) on a ladder that ends within 3 hours of signing, or polled
 * (RFC 8936) by its own stream's receiver only; cancelled once its stream
 * or client goes, or it's older than the 24 hours receivers accept.
 */
final class SsfDeliveryTest extends TestCase
{
    use DeliversLogoutTokens;

    private const string PUSH = 'https://push.example/ssf';

    /** The clock stands still unless a test moves it: the timestamps asserted are the second the event happened in. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    /** @return array<int, array{int}> */
    public static function refusals(): array
    {
        return ['400' => [400], '401' => [401], '404' => [404], '204' => [204]];
    }

    /** @return array<int, array{int}> */
    public static function notNow(): array
    {
        return ['429' => [429], '408' => [408], '503' => [503]];
    }

    /** @return array<string, array{callable(Client, Stream): mixed}> */
    public static function deadStreams(): array
    {
        return [
            'a disabled stream' => [fn (Client $client, Stream $stream) => $stream->forceFill(['status' => Stream::DISABLED])->save()],
            'a paused stream' => [fn (Client $client, Stream $stream) => $stream->forceFill(['status' => Stream::PAUSED])->save()],
            'a removed stream' => [fn (Client $client, Stream $stream) => $stream->delete()],
            'a stream turned to poll' => [fn (Client $client, Stream $stream) => $stream->forceFill(['delivery_method' => Stream::POLL])->save()],
            'a revoked client' => [fn (Client $client, Stream $stream) => $client->forceFill(['revoked' => true])->save()],
        ];
    }

    public function test_a_set_names_its_receiver_its_event_and_the_session_and_nothing_else(): void
    {
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::response('', 202));
        $eventId = $this->event();

        $this->enqueue($eventId, [$app], sid: 'sid-at-app');
        $this->work();

        $delivery = $this->deliveryTo($app);
        $request = $this->sent()[0];
        $this->assertSame(self::PUSH, $request->url());
        $this->assertSame('application/secevent+jwt', $request->header('Content-Type')[0]);
        $this->assertSame('application/json', $request->header('Accept')[0]);
        $this->assertFalse($request->hasHeader('Authorization'));

        [$header, $claims] = $this->decode($request->body());
        $kid = app(SigningKeys::class)->current()->kid;
        $this->assertSame(['typ' => 'secevent+jwt', 'alg' => 'RS256', 'kid' => $kid], $header);
        $this->assertSame([
            'iss' => 'https://idp.example',
            'jti' => $delivery->jti,
            'iat' => now()->getTimestamp(),
            'aud' => $app->id,
            'txn' => $this->txnIn($eventId, $app->id),
            'sub_id' => [
                'format' => 'complex',
                'user' => ['format' => 'iss_sub', 'iss' => 'https://idp.example', 'sub' => 'sub-at-app'],
                'session' => ['format' => 'opaque', 'id' => 'sid-at-app'],
            ],
            'events' => [Streams::SESSION_REVOKED => [
                'event_timestamp' => now()->getTimestamp(),
                'reason_admin' => ['en' => 'The session ended at the identity provider.'],
            ]],
        ], $claims);
        $this->assertSignedWith($kid, $request->body());

        $this->assertSame(['delivered', 202, 1, null], [$delivery->status, (int) $delivery->last_status, (int) $delivery->attempts, $delivery->last_error]);
        $this->assertNotNull($delivery->delivered_at);
        $this->assertSame($request->body(), app(Secrets::class)->decrypt(Secrets::SECURITY_EVENT_TOKENS, $delivery->token), 'Kept encrypted, as sent.');
        $this->assertStringNotContainsString($request->body(), $delivery->token);
    }

    public function test_apps_in_one_sector_share_an_events_txn_and_apps_in_another_cant_match_it(): void
    {
        $a = $this->receiver('a');
        $b = $this->receiver('b');
        $alsoA = $this->receiver('also-a');
        $a->forceFill(['sector' => 'https://a.example'])->save();
        $alsoA->forceFill(['sector' => 'https://a.example'])->save();
        $first = $this->event();
        $second = $this->event();

        $this->enqueue($first, [$a, $b, $alsoA]);
        $this->enqueue($second, [$a]);

        $txn = fn (Client $client, string $eventId) => $this->decode($this->tokenOwed($client, $eventId))[1]['txn'];
        $this->assertSame($txn($a, $first), $txn($alsoA, $first), 'One sector, one txn per event.');
        $this->assertNotSame($txn($a, $first), $txn($b, $first), 'Two sectors\' pairwise subs can\'t be joined on it.');
        $this->assertNotSame($txn($a, $first), $txn($a, $second), 'Still one per event.');
        $this->assertNotContains(DB::table('lanyard_security_events')->where('id', $first)->value('txn'), [$txn($a, $first), $txn($b, $first)], 'The event\'s own txn is sent to nobody.');
        $this->assertSame([$this->txnIn($first, 'https://a.example'), $this->txnIn($first, $b->id)], [$txn($a, $first), $txn($b, $first)]);
    }

    public function test_an_iss_sub_stream_names_the_person_alone_and_a_person_wide_event_names_no_session(): void
    {
        $simple = $this->receiver('simple', 'https://simple.example/ssf');
        app(Streams::class)->setSubjectFormat($simple, Stream::ISS_SUB);
        $complex = $this->receiver('complex', 'https://complex.example/ssf');
        $this->receiversAnswer(Http::response('', 202));

        $this->enqueue($this->event(), [$simple], sid: 'a-sid');
        $this->enqueue($this->event(), [$complex], sid: null);
        $this->work();
        $this->work();

        $subjects = collect($this->sent())->mapWithKeys(fn (Request $request) => [$request->url() => $this->decode($request->body())[1]['sub_id']]);
        $this->assertSame(['format' => 'iss_sub', 'iss' => 'https://idp.example', 'sub' => 'sub-at-simple'], $subjects['https://simple.example/ssf']);
        $this->assertSame(['format' => 'complex', 'user' => ['format' => 'iss_sub', 'iss' => 'https://idp.example', 'sub' => 'sub-at-complex']], $subjects['https://complex.example/ssf']);
    }

    public function test_the_reason_and_initiator_come_from_the_event_and_the_events_own_claims_are_kept(): void
    {
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::response('', 202));

        app(SsfDeliveries::class)->enqueue(
            $this->event(reason: ['en' => 'An administrator reset the password.'], initiator: 'admin'),
            Streams::CREDENTIAL_CHANGE,
            [['client_id' => $app->id, 'sub' => 'sub-at-app']],
            ['credential_type' => 'password', 'change_type' => 'update'],
        );
        $this->work();

        $this->assertSame([Streams::CREDENTIAL_CHANGE => [
            'event_timestamp' => now()->getTimestamp(),
            'initiating_entity' => 'admin',
            'reason_admin' => ['en' => 'An administrator reset the password.'],
            'credential_type' => 'password',
            'change_type' => 'update',
        ]], $this->decode($this->sent()[0]->body())[1]['events']);
    }

    public function test_an_event_is_owed_to_every_client_whose_live_stream_delivers_its_type_and_no_other(): void
    {
        $pushed = $this->receiver('pushed', self::PUSH);
        $polled = $this->receiver('polled');
        $sessionsOnly = $this->registerReceiver('sessions-only');
        app(Streams::class)->create($sessionsOnly, Stream::POLL, null, null, [Streams::SESSION_REVOKED]);
        $noStream = $this->registerReceiver('no-stream');
        $disabled = $this->receiver('disabled');
        Stream::query()->where('client_id', $disabled->id)->update(['status' => Stream::DISABLED]);
        $revoked = $this->receiver('revoked');
        $revoked->forceFill(['revoked' => true])->save();
        Http::fake();

        $this->enqueue($this->event(), [$pushed, $polled, $sessionsOnly, $noStream, $disabled, $revoked], type: Streams::CREDENTIAL_CHANGE);

        $this->assertEqualsCanonicalizing(
            [[$pushed->id, 'ssf_push', $this->streamOf($pushed)->id], [$polled->id, 'ssf_poll', $this->streamOf($polled)->id]],
            DB::table('lanyard_event_deliveries')->get()->map(fn (stdClass $delivery) => [$delivery->client_id, $delivery->channel, $delivery->stream_id])->all(),
        );
        $this->assertSame(1, DB::table('jobs')->count(), 'Only the push is queued.');
    }

    public function test_only_the_events_lanyard_sends_are_enqueued(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(SsfDeliveries::class)->enqueue($this->event(), 'https://schemas.openid.net/secevent/risc/event-type/account-disabled', []);
    }

    public function test_a_stream_with_an_authorization_header_has_every_push_carry_it(): void
    {
        $app = $this->registerReceiver('app');
        app(Streams::class)->create($app, Stream::PUSH, self::PUSH, 'Bearer for-the-receiver', Streams::EVENTS);
        $this->receiversAnswer(Http::response('', 200));

        $this->enqueue($this->event(), [$app]);
        $this->work();

        $this->assertSame('Bearer for-the-receiver', $this->sent()[0]->header('Authorization')[0]);
        $this->assertSame('delivered', $this->deliveryTo($app)->status, '200 delivers it too.');
    }

    #[DataProvider('notNow')]
    public function test_a_retry_resends_the_identical_bytes(int $status): void
    {
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::sequence()->push('', $status)->push('', 202));

        $this->enqueue($this->event(), [$app]);
        $this->work();
        $this->assertSame(['pending', 1, $status], [$this->deliveryTo($app)->status, (int) $this->deliveryTo($app)->attempts, (int) $this->deliveryTo($app)->last_status]);

        $this->travel(9)->seconds();
        $this->work();
        $this->assertCount(1, $this->sent(), 'Not before the first backoff.');

        $this->travel(1)->seconds();
        $this->work();

        [$first, $second] = $this->sent();
        $this->assertSame($first->body(), $second->body());
        $this->assertSame(['delivered', 2], [$this->deliveryTo($app)->status, (int) $this->deliveryTo($app)->attempts]);
    }

    public function test_a_network_error_is_tried_again_with_the_same_bytes(): void
    {
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::sequence()->pushFailedConnection()->push('', 202));

        $this->enqueue($this->event(), [$app]);
        $this->work();
        $this->travel(10)->seconds();
        $this->work();

        [$first, $second] = $this->sent();
        $this->assertSame($first->body(), $second->body());
        $this->assertSame('delivered', $this->deliveryTo($app)->status);
    }

    public function test_the_next_attempt_waits_as_long_as_retry_after_asks(): void
    {
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::sequence()->push('', 429, ['Retry-After' => '120'])->push('', 202));

        $this->enqueue($this->event(), [$app]);
        $this->work();
        $this->travel(119)->seconds();
        $this->work();
        $this->assertCount(1, $this->sent());

        $this->travel(1)->seconds();
        $this->work();
        $this->assertSame('delivered', $this->deliveryTo($app)->status);
    }

    #[DataProvider('refusals')]
    public function test_any_other_answer_fails_it_with_the_receivers_err_and_no_retry(int $status): void
    {
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::response(['err' => 'invalid_audience', 'description' => 'Issued for another receiver.'], $status));

        $this->enqueue($this->event(), [$app]);
        $this->work();

        $delivery = $this->deliveryTo($app);
        $this->assertSame(['failed', $status, 'invalid_audience: Issued for another receiver.'], [$delivery->status, (int) $delivery->last_status, $delivery->last_error]);
        $this->assertSame(1, DB::table('failed_jobs')->count());

        $this->travel(1)->day();
        $this->work();
        $this->sweep();
        $this->assertCount(1, $this->sent());
    }

    public function test_a_refusal_without_an_err_records_the_status(): void
    {
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::response('<html>nope</html>', 403));

        $this->enqueue($this->event(), [$app]);
        $this->work();

        $this->assertSame('The receiver answered 403.', $this->deliveryTo($app)->last_error);
    }

    public function test_a_redirect_is_not_followed(): void
    {
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::response('', 302, ['Location' => 'https://elsewhere.example/ssf']));

        $this->enqueue($this->event(), [$app]);
        $this->work();

        $this->assertCount(1, $this->sent());
        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://elsewhere.example'));
        $this->assertSame(['failed', 302], [$this->deliveryTo($app)->status, (int) $this->deliveryTo($app)->last_status]);
    }

    public function test_outside_local_and_testing_nothing_is_sent_once_the_push_turns_out_to_reach_a_special_use_address(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($listener);
        $port = (int) parse_url('tcp://'.stream_socket_get_name($listener, false), PHP_URL_PORT);
        $app = $this->receiver('app', self::PUSH);
        // Set up as a public host, which has come to resolve to this machine since.
        Stream::query()->where('client_id', $app->id)->update(['endpoint_url' => "http://localhost:{$port}/ssf"]);
        Http::allowStrayRequests();
        $this->enqueue($this->event(), [$app]);

        $this->app?->detectEnvironment(fn () => 'production');
        $this->work();

        $this->assertSame('failed', $this->deliveryTo($app)->status);
        $this->assertStringContainsString('special-use address', (string) $this->deliveryTo($app)->last_error);
        $connection = stream_socket_accept($listener, 1);
        $this->assertNotFalse($connection, 'curl never connected');
        stream_set_timeout($connection, 1);
        $this->assertSame('', stream_get_contents($connection), 'The SET was sent');

        $this->travel(1)->hour();
        $this->work();
        $this->sweep();
        $this->assertFalse(@stream_socket_accept($listener, 0.2), 'Tried again');
    }

    /** @return array<string, array{string, array{string, int, string|null}}> what a receiver answers, raw, and the delivery's status, last status and error after it */
    public static function bigAnswers(): array
    {
        $json = fn (string $err, int $bytes) => (string) json_encode(['err' => $err, 'description' => str_repeat('a', $bytes)]);
        $answer = fn (string $status, string $body, string $headers = '') => "HTTP/1.1 {$status}\r\nContent-Type: application/json\r\n{$headers}Content-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n{$body}";

        return [
            'a refusal over the limit' => [$answer('400 Bad Request', $json('too_long', 1 << 20)), ['failed', 400, 'The receiver answered 400, with more than 4096 bytes, unread.']],
            'a compressed refusal' => [$answer('400 Bad Request', (string) gzencode($json('inflated', 1 << 21)), "Content-Encoding: gzip\r\n"), ['failed', 400, 'The receiver answered 400.']],
            'a 503 over the limit' => [$answer('503 Service Unavailable', str_repeat('<p>down</p>', 1000)), ['pending', 503, 'The receiver answered 503.']],
            'a 202 over the limit' => [$answer('202 Accepted', str_repeat('x', 5000)), ['delivered', 202, null]],
        ];
    }

    /** @param  array{string, int, string|null}  $after */
    #[DataProvider('bigAnswers')]
    public function test_a_receivers_answer_is_read_up_to_4_kb_as_sent_and_past_that_counts_by_its_status(string $raw, array $after): void
    {
        $app = $this->receiver('app', self::PUSH);
        [$receiver, $port] = $this->receiverAnswering($raw);
        Stream::query()->where('client_id', $app->id)->update(['endpoint_url' => "http://127.0.0.1:{$port}/ssf"]);
        Http::allowStrayRequests();
        $this->enqueue($this->event(), [$app]);

        $this->work();
        proc_close($receiver);

        $delivery = $this->deliveryTo($app);
        $this->assertSame($after, [$delivery->status, (int) $delivery->last_status, $delivery->last_error]);
    }

    /** @param  callable(Client, Stream): mixed  $kill */
    #[DataProvider('deadStreams')]
    public function test_a_push_whose_stream_or_client_went_is_cancelled_not_sent(callable $kill): void
    {
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::response('', 202));
        $this->enqueue($this->event(), [$app]);

        $kill($app, $this->streamOf($app));
        $this->work();

        Http::assertNothingSent();
        $this->assertSame('cancelled', $this->deliveryTo($app)->status);
    }

    public function test_a_retry_whose_client_was_revoked_meanwhile_is_cancelled_not_sent(): void
    {
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::response('', 503));
        $this->enqueue($this->event(), [$app]);
        $this->work();

        $app->forceFill(['revoked' => true])->save();
        $this->travel(10)->seconds();
        $this->work();

        $this->assertCount(1, $this->sent());
        $this->assertSame('cancelled', $this->deliveryTo($app)->status);
    }

    public function test_a_set_waiting_when_its_key_is_revoked_goes_out_signed_with_a_published_key_and_the_same_claims(): void
    {
        $pushed = $this->receiver('pushed', self::PUSH);
        $polled = $this->receiver('polled');
        $this->receiversAnswer(Http::sequence()->push('', 503)->push('', 202));
        $this->enqueue($this->event(), [$pushed, $polled]);
        $this->work();
        $revoked = app(SigningKeys::class)->current()->kid;

        app(SigningKeys::class)->revoke($revoked);
        $this->travel(10)->seconds();
        $this->work();
        $sets = $this->poll($polled)->assertOk()->json('sets');

        [$first, $retry] = $this->sent();
        $this->assertSame('delivered', $this->deliveryTo($pushed)->status);
        foreach (['the retried push' => [$retry->body(), $first->body()], 'the poll' => [array_values($sets)[0], $this->tokenOwed($polled, $this->deliveryTo($polled)->event_id)]] as $what => [$sent, $signed]) {
            $kid = $this->decode($sent)[0]['kid'];
            $this->assertNotSame($revoked, $kid, $what);
            $this->assertSignedWith($kid, $sent);
            $this->assertSame($this->rawClaims($signed), $this->rawClaims($sent), "{$what}: the claims as first signed, jti, iat and txn included.");
        }
    }

    public function test_the_ladders_last_attempt_falls_within_3_hours_of_signing(): void
    {
        $app = $this->receiver('app', self::PUSH);
        $attemptedAt = [];
        $this->receiversAnswer(function () use (&$attemptedAt) {
            $attemptedAt[] = now()->getTimestamp();

            return Http::response('', 503);
        });
        $signedAt = now()->getTimestamp();

        $this->enqueue($this->event(), [$app]);
        $this->pushUntilItEnds($app);

        $this->assertSame(PushSecurityEvent::ATTEMPTS, count($attemptedAt));
        $this->assertSame(PushSecurityEvent::BACKOFF, array_map(fn (int $at, int $before) => $at - $before, array_slice($attemptedAt, 1), array_slice($attemptedAt, 0, -1)));
        $this->assertLessThanOrEqual($signedAt + 3 * 3600, end($attemptedAt));
        $this->assertSame(['failed', 7], [$this->deliveryTo($app)->status, (int) $this->deliveryTo($app)->attempts]);
    }

    public function test_retry_after_is_cut_to_fit_the_3_hours(): void
    {
        $app = $this->receiver('app', self::PUSH);
        $attemptedAt = [];
        $this->receiversAnswer(function () use (&$attemptedAt) {
            $attemptedAt[] = now()->getTimestamp();

            return Http::response('', 429, ['Retry-After' => '7200']);
        });
        $signedAt = now()->getTimestamp();

        $this->enqueue($this->event(), [$app]);
        $this->pushUntilItEnds($app);

        $this->assertSame([$signedAt, $signedAt + 7200, $signedAt + 3 * 3600], $attemptedAt);
        $this->assertSame('failed', $this->deliveryTo($app)->status);
    }

    public function test_a_retry_the_queue_runs_too_late_for_the_3_hours_fails_unsent(): void
    {
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::response('', 503));
        $this->enqueue($this->event(), [$app]);
        $this->work();

        $this->travel(3)->hours();
        $this->travel(1)->seconds();
        $this->work();

        $this->assertCount(1, $this->sent());
        $this->assertSame('failed', $this->deliveryTo($app)->status);
        $this->assertStringStartsWith('Out of time', (string) $this->deliveryTo($app)->last_error);
    }

    public function test_the_sweep_sends_again_a_push_the_queue_lost(): void
    {
        config(['queue.default' => 'sync']);
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::sequence()->push('', 503)->push('', 202));

        $this->enqueue($this->event(), [$app]);
        $this->assertSame(['pending', 1], [$this->deliveryTo($app)->status, (int) $this->deliveryTo($app)->attempts], 'The sync queue runs it at once, and has no retry.');

        $this->travel(10)->seconds();
        $this->sweep();
        $this->assertCount(1, $this->sent(), 'Not before a queue would have tried again.');

        $this->travel(5)->minutes();
        $this->sweep();

        $this->assertSame('delivered', $this->deliveryTo($app)->status);
        [$first, $second] = $this->sent();
        $this->assertSame($first->body(), $second->body());
    }

    public function test_a_copy_of_a_push_that_isnt_due_sends_nothing_so_the_ladder_holds(): void
    {
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::response('', 503));
        $this->enqueue($this->event(), [$app]);
        $this->work();

        // The workers lag: the sweep sends again what the queue still holds.
        $this->travel(6)->minutes();
        $this->sweep();
        $this->assertSame(2, DB::table('jobs')->count(), 'The released copy and the sweep\'s.');
        $this->work();
        $this->work();
        $this->assertCount(2, $this->sent(), 'The second attempt; the other copy wasn\'t due and sent nothing.');
        $this->assertSame(1, DB::table('jobs')->count());

        $this->travel(PushSecurityEvent::BACKOFF[1] - 1)->seconds();
        $this->work();
        $this->assertCount(2, $this->sent(), 'Not before the ladder\'s next step.');
        $this->travel(1)->seconds();
        $this->work();
        $this->assertCount(3, $this->sent());
        $this->assertSame(3, (int) $this->deliveryTo($app)->attempts);
    }

    public function test_failures_within_the_window_hold_back_the_receivers_other_pushes_while_other_receivers_go_on(): void
    {
        $down = $this->receiver('down', 'https://down.example/ssf');
        $up = $this->receiver('up', 'https://up.example/ssf');
        $this->receiversAnswerEach(['down' => Http::response('', 503), 'up' => Http::response('', 202)]);
        foreach (range(1, ThrottlePerClient::FAILURES + 1) as $set) {
            $this->enqueue($this->event(), [$down]);
        }
        $this->enqueue($this->event(), [$up]);

        $this->workEach(ThrottlePerClient::FAILURES);
        $this->assertSame(ThrottlePerClient::FAILURES, $this->pushesTo('down'));

        $this->work();
        $heldBack = DB::table('lanyard_event_deliveries')->where('client_id', $down->id)->orderByDesc('id')->first();
        $this->assertSame(ThrottlePerClient::FAILURES, $this->pushesTo('down'), 'Held back, not sent.');
        $this->assertSame(['pending', 0], [$heldBack?->status, (int) $heldBack?->attempts], 'No attempt spent waiting.');

        $this->work();
        $this->assertSame('delivered', $this->deliveryTo($up)->status);

        $this->receiversAnswerEach(['down' => Http::response('', 202)]);
        $this->travel(ThrottlePerClient::WINDOW_SECONDS + 5)->seconds();
        $this->workEach(ThrottlePerClient::FAILURES + 1);
        $this->assertSame(['delivered'], DB::table('lanyard_event_deliveries')->where('client_id', $down->id)->distinct()->pluck('status')->all(), 'Every push, the held-back one too, once the window is over.');
    }

    public function test_the_sweep_leaves_a_held_back_receivers_pushes_to_their_jobs(): void
    {
        $down = $this->receiver('down', 'https://down.example/ssf');
        $this->receiversAnswerEach(['down' => Http::response('', 503)]);
        $this->enqueue($this->event(), [$down]);
        $this->work();
        DB::table('jobs')->delete();
        $this->travel(6)->minutes();

        foreach (range(1, ThrottlePerClient::FAILURES) as $set) {
            $this->enqueue($this->event(), [$down]);
        }
        $this->workEach(ThrottlePerClient::FAILURES);
        $this->sweep();
        $this->assertSame(ThrottlePerClient::FAILURES, DB::table('jobs')->count(), 'The lost push waits while the receiver is held back.');

        $this->travel(ThrottlePerClient::WINDOW_SECONDS)->seconds();
        $this->sweep();
        $this->assertSame(ThrottlePerClient::FAILURES + 1, DB::table('jobs')->count(), 'Sent again once it no longer is.');
    }

    public function test_a_push_held_back_again_and_again_is_still_owed_and_its_job_still_queued(): void
    {
        $down = $this->receiver('down', 'https://down.example/ssf');
        $this->receiversAnswerEach(['down' => Http::response('', 503)]);
        foreach (range(1, ThrottlePerClient::FAILURES + 1) as $set) {
            $this->enqueue($this->event(), [$down]);
        }

        // Half an hour of a worker taking each job when it's due: under the breaker, each is held back more often than it has attempts.
        $until = now()->addMinutes(30)->getTimestamp();
        while (($due = DB::table('jobs')->min('available_at')) !== null && $due <= $until) {
            $this->travelTo(Carbon::createFromTimestamp(max($due, now()->getTimestamp())));
            $this->work();
        }

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(['pending'], DB::table('lanyard_event_deliveries')->distinct()->pluck('status')->all());
        $this->assertSame(ThrottlePerClient::FAILURES + 1, DB::table('jobs')->count());
    }

    public function test_a_set_older_than_24_hours_is_cancelled_by_the_sweep_and_never_polled(): void
    {
        $app = $this->receiver('app');
        $this->enqueue($this->event(), [$app]);

        $this->travel(24)->hours();
        $this->sweep();
        $this->assertSame('pending', $this->deliveryTo($app)->status);

        $this->travel(1)->seconds();
        $this->poll($app)->assertOk()->assertExactJson(['sets' => [], 'moreAvailable' => false]);
        $this->sweep();

        $this->assertSame(['cancelled', 'Older than the 24 hours receivers accept a SET for.'], [$this->deliveryTo($app)->status, $this->deliveryTo($app)->last_error]);
    }

    public function test_a_push_older_than_24_hours_is_cancelled_not_sent(): void
    {
        config(['queue.default' => 'null']);
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::response('', 202));
        $this->enqueue($this->event(), [$app]);

        $this->travel(24)->hours();
        $this->travel(1)->seconds();
        $this->app?->call([new PushSecurityEvent((int) $this->deliveryTo($app)->id, now()->addDay()->toDateTimeImmutable()), 'handle']);

        Http::assertNothingSent();
        $this->assertSame('cancelled', $this->deliveryTo($app)->status);
    }

    public function test_a_poll_returns_and_acknowledges_only_that_streams_sets(): void
    {
        $mine = $this->receiver('mine');
        $theirs = $this->receiver('theirs');
        $this->enqueue($this->event(), [$mine, $theirs]);
        $myJti = $this->deliveryTo($mine)->jti;
        $theirJti = $this->deliveryTo($theirs)->jti;

        $sets = $this->poll($mine)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('sets');
        $this->assertSame([$myJti], array_keys($sets));
        $this->assertSame($mine->id, $this->decode($sets[$myJti])[1]['aud']);
        $this->assertSame(app(Secrets::class)->decrypt(Secrets::SECURITY_EVENT_TOKENS, $this->deliveryTo($mine)->token), $sets[$myJti]);

        $this->poll($mine, ['ack' => [$myJti, $theirJti]])->assertOk()->assertExactJson(['sets' => [], 'moreAvailable' => false]);

        $this->assertSame('delivered', $this->deliveryTo($mine)->status);
        $this->assertNotNull($this->deliveryTo($mine)->delivered_at);
        $this->assertSame('pending', $this->deliveryTo($theirs)->status, 'Another stream\'s jti acknowledges nothing.');
        $this->assertSame([$theirJti], array_keys($this->poll($theirs)->json('sets')));
    }

    public function test_set_errs_fail_what_they_name_of_the_streams_own_sets(): void
    {
        $mine = $this->receiver('mine');
        $theirs = $this->receiver('theirs');
        $this->enqueue($this->event(), [$mine, $theirs]);
        $myJti = $this->deliveryTo($mine)->jti;
        $theirJti = $this->deliveryTo($theirs)->jti;

        $this->poll($mine, ['setErrs' => [
            $myJti => ['err' => 'invalid_key', 'description' => 'No key with that kid.'],
            $theirJti => ['err' => 'invalid_request'],
        ]])->assertOk()->assertExactJson(['sets' => [], 'moreAvailable' => false]);

        $this->assertSame(['failed', 'invalid_key: No key with that kid.'], [$this->deliveryTo($mine)->status, $this->deliveryTo($mine)->last_error]);
        $this->assertSame('pending', $this->deliveryTo($theirs)->status);
    }

    public function test_a_poll_returns_at_most_max_events_oldest_first_and_says_more_are_waiting(): void
    {
        $app = $this->receiver('app');
        foreach (range(1, 3) as $event) {
            $this->enqueue($this->event(), [$app]);
        }
        $jtis = DB::table('lanyard_event_deliveries')->orderBy('id')->pluck('jti')->all();

        $this->poll($app, ['maxEvents' => 0])->assertOk()->assertExactJson(['sets' => [], 'moreAvailable' => true]);
        $first = $this->poll($app, ['maxEvents' => 2, 'returnImmediately' => false])->assertOk()->assertJsonPath('moreAvailable', true);
        $this->assertSame(array_slice($jtis, 0, 2), array_keys($first->json('sets')));

        $rest = $this->poll($app, ['ack' => array_slice($jtis, 0, 2)])->assertOk()->assertJsonPath('moreAvailable', false);
        $this->assertSame([$jtis[2]], array_keys($rest->json('sets')));
    }

    public function test_a_stream_that_isnt_enabled_is_polled_nothing_and_what_it_was_owed_is_cancelled(): void
    {
        $app = $this->receiver('app');
        $this->enqueue($this->event(), [$app]);
        Stream::query()->update(['status' => Stream::PAUSED]);

        $this->poll($app)->assertOk()->assertExactJson(['sets' => [], 'moreAvailable' => false]);

        $this->assertSame(['cancelled', 'Its stream is paused.'], [$this->deliveryTo($app)->status, $this->deliveryTo($app)->last_error]);
    }

    public function test_a_poll_is_refused_without_a_poll_stream_ssf_read_or_a_well_formed_body(): void
    {
        $pushed = $this->receiver('pushed', self::PUSH);
        $noStream = $this->registerReceiver('no-stream');
        $polled = $this->receiver('polled');
        $manageOnly = $this->registerReceiver('manager', ['ssf.manage']);
        app(Streams::class)->setByOperator($manageOnly, Stream::POLL, null);
        $this->enqueue($this->event(), [$polled]);

        $this->poll($pushed)->assertNotFound()->assertJsonPath('error', 'not_found');
        $this->poll($noStream)->assertNotFound();
        $this->withoutToken()->postJson(route('lanyard.ssf.poll'))->assertUnauthorized();
        $this->withToken($this->tokenFor($manageOnly, 'ssf.manage'))->postJson(route('lanyard.ssf.poll'))
            ->assertForbidden()->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="ssf.read"');

        foreach ([
            'a negative maxEvents' => ['maxEvents' => -1],
            'a maxEvents that isn\'t a number' => ['maxEvents' => 'all'],
            'a returnImmediately that isn\'t a boolean' => ['returnImmediately' => 'later'],
            'an ack that isn\'t a list' => ['ack' => ['a' => 'b']],
            'an ack of something but strings' => ['ack' => [['jti']]],
            'a setErr without its err' => ['setErrs' => [$this->deliveryTo($polled)->jti => ['description' => 'no err']]],
        ] as $what => $body) {
            $this->poll($polled, $body)->assertStatus(400)->assertJsonPath('error', 'invalid_request');
            $this->assertSame('pending', $this->deliveryTo($polled)->status, $what);
        }

        foreach (['not json', '["a list"]', '"a string"'] as $body) {
            $this->call('POST', route('lanyard.ssf.poll'), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokenFor($polled)], content: $body)
                ->assertStatus(400)->assertJsonPath('error_description', 'The body is a JSON object.');
        }
    }

    public function test_verification_pushes_a_verification_set_with_the_state_on_the_stream(): void
    {
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::response('', 202));

        $this->verify($app, ['stream_id' => $this->streamOf($app)->id, 'state' => 'the-state'])->assertNoContent();
        $this->work();

        [, $claims] = $this->decode($this->sent()[0]->body());
        $this->assertSame(['format' => 'opaque', 'id' => $this->streamOf($app)->id], $claims['sub_id']);
        $this->assertSame([SsfDeliveries::VERIFICATION => ['state' => 'the-state']], $claims['events']);
        $this->assertSame($app->id, $claims['aud']);
        $this->assertArrayNotHasKey('sub', $claims);
        $this->assertArrayNotHasKey('exp', $claims);
        $this->assertSame(
            [SecurityEvents::STREAM_VERIFICATION, SecurityEvents::STREAM_TARGET, $app->id, $this->streamOf($app)->id],
            array_values((array) DB::table('lanyard_security_events')->sole(['type', 'target_type', 'client_id', 'stream_id'])),
        );
        $this->assertSame('delivered', $this->deliveryTo($app)->status);
    }

    public function test_verification_without_a_state_is_polled_like_any_set(): void
    {
        $app = $this->receiver('app');

        $this->verify($app, ['stream_id' => $this->streamOf($app)->id])->assertNoContent();

        $sets = $this->poll($app)->json('sets');
        $this->assertCount(1, $sets);
        $this->assertEquals((object) [SsfDeliveries::VERIFICATION => new stdClass], json_decode($this->rawClaims((string) reset($sets)))->events, 'An empty object, not a list.');
    }

    public function test_verification_is_refused_for_a_state_too_long_and_throttled_per_stream(): void
    {
        $app = $this->receiver('app');
        $id = $this->streamOf($app)->id;

        $this->verify($app, ['stream_id' => $id, 'state' => str_repeat('s', 1025)])->assertStatus(400)->assertJsonPath('error', 'invalid_request');

        foreach (range(1, 10) as $verification) {
            $this->verify($app, ['stream_id' => $id])->assertNoContent();
        }
        $this->verify($app, ['stream_id' => $id])->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('error', 'too_many_requests');
        $this->assertSame(10, DB::table('lanyard_event_deliveries')->count());

        $this->travel(1)->minute();
        $this->verify($app, ['stream_id' => $id])->assertNoContent();
    }

    public function test_removing_a_stream_cancels_what_it_was_still_owed(): void
    {
        $app = $this->receiver('app');
        $this->enqueue($this->event(), [$app]);

        $this->withToken($this->tokenFor($app))->deleteJson(route('lanyard.ssf.stream.delete', ['stream_id' => $this->streamOf($app)->id]))->assertNoContent();

        $this->assertSame(['cancelled', 'Its stream was removed.'], [$this->deliveryTo($app)->status, $this->deliveryTo($app)->last_error]);
    }

    public function test_lanyard_deliveries_lists_a_failed_set_and_resends_the_same_bytes(): void
    {
        $app = $this->receiver('app', self::PUSH);
        $this->receiversAnswer(Http::response(['err' => 'invalid_key'], 400));
        $this->enqueue($this->event(), [$app]);
        $this->work();
        $delivery = $this->deliveryTo($app);

        $output = $this->deliveries();
        foreach ([(string) $delivery->id, "app ({$app->id})", 'session.ended', 'ssf_push', 'invalid_key'] as $shown) {
            $this->assertStringContainsString($shown, $output);
        }

        $this->receiversAnswer(Http::response('', 202));
        $this->assertStringContainsString('Sending 1 SETs again.', $this->deliveries(['id' => [(string) $delivery->id], '--retry' => true]));
        $this->work();

        $this->assertSame(['delivered', 1], [$this->deliveryTo($app)->status, (int) $this->deliveryTo($app)->attempts]);
        $this->assertSame(app(Secrets::class)->decrypt(Secrets::SECURITY_EVENT_TOKENS, $delivery->token), $this->sent()[0]->body());
        $this->assertStringContainsString('No SSF delivery has failed.', $this->deliveries());
    }

    public function test_lanyard_deliveries_owes_a_failed_poll_set_again_but_not_one_older_than_24_hours(): void
    {
        $app = $this->receiver('app');
        $this->enqueue($this->event(), [$app]);
        $old = $this->deliveryTo($app);
        $this->travel(23)->hours();
        $this->enqueue($this->event(), [$app]);
        $young = DB::table('lanyard_event_deliveries')->where('id', '!=', $old->id)->sole();
        $this->poll($app, ['setErrs' => [$old->jti => ['err' => 'invalid_request'], $young->jti => ['err' => 'invalid_request']]])->assertOk();

        $this->travel(2)->hours();
        $output = $this->deliveries(['--retry' => true]);

        $this->assertStringContainsString('Sending 1 SETs again.', $output);
        $this->assertStringContainsString('1 SETs are older than the 24 hours receivers accept them for, and stay failed.', $output);
        $this->assertSame([$young->jti], array_keys($this->poll($app)->json('sets')));
        $this->assertSame('failed', DB::table('lanyard_event_deliveries')->where('id', $old->id)->value('status'));
    }

    /** Works the queue as the job's releases ask, until the delivery is no longer pending. */
    private function pushUntilItEnds(Client $client): void
    {
        $this->work();

        while ($this->deliveryTo($client)->status === 'pending') {
            $this->travelTo(Carbon::parse((string) $this->deliveryTo($client)->next_attempt_at));
            $this->work();
        }
    }

    /**
     * A confidential client with tokens of its own and an operator's stream:
     * pushed to this URL, or polled.
     */
    private function receiver(string $name, ?string $push = null): Client
    {
        $client = $this->registerReceiver($name);
        app(Streams::class)->setByOperator($client, $push === null ? Stream::POLL : Stream::PUSH, $push);

        return $client;
    }

    /** @param  list<string>  $scopes */
    private function registerReceiver(string $name, array $scopes = ['ssf.read', 'ssf.manage']): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: $name,
            redirectUris: ["https://{$name}.example/callback"],
            scopes: ['openid', ...$scopes],
            clientCredentials: true,
            secret: $this->secretOf($name),
            access: ClientAccess::Everyone,
        ));
    }

    private function tokenFor(Client $client, string $scope = 'ssf.read ssf.manage'): string
    {
        $this->withoutToken();

        return (string) $this->post(route('lanyard.token'), [
            'grant_type' => 'client_credentials',
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
            'scope' => $scope,
        ])->assertOk()->json('access_token');
    }

    /** @param  array<string, string>|null  $reason */
    private function event(?array $reason = null, ?string $initiator = null): string
    {
        $id = (string) Str::ulid();

        DB::table('lanyard_security_events')->insert([
            'id' => $id,
            'type' => SecurityEvents::SESSION_ENDED,
            'target_type' => SecurityEvents::SESSION_TARGET,
            'txn' => (string) Str::uuid(),
            'initiator' => $initiator,
            'reason' => $reason === null ? null : json_encode($reason),
            'occurred_at' => now(),
            'created_at' => now(),
        ]);

        return $id;
    }

    /** @param  list<Client>  $clients  each named by its own sub ("sub-at-<name>") */
    private function enqueue(string $eventId, array $clients, ?string $sid = null, string $type = Streams::SESSION_REVOKED): void
    {
        app(SsfDeliveries::class)->enqueue($eventId, $type, array_map(fn (Client $client) => ['client_id' => $client->id, 'sub' => "sub-at-{$client->name}", 'sid' => $sid], $clients));
    }

    /** The SET owed to the client for the event, as signed. */
    private function tokenOwed(Client $client, string $eventId): string
    {
        $token = DB::table('lanyard_event_deliveries')->where(['client_id' => $client->id, 'event_id' => $eventId])->value('token');

        return app(Secrets::class)->decrypt(Secrets::SECURITY_EVENT_TOKENS, (string) $token);
    }

    /** The event's txn as a sector sees it: the first 128 bits of SHA-256 over "<txn>|<sector>", written as a UUID. */
    private function txnIn(string $eventId, string $sector): string
    {
        $hash = hash('sha256', DB::table('lanyard_security_events')->where('id', $eventId)->value('txn').'|'.$sector);

        return implode('-', [substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12)]);
    }

    /**
     * A receiver on a port of this machine, in a process of its own, that
     * reads one request and answers it with these bytes, as they are.
     *
     * @return array{resource, int} the process and its port
     */
    private function receiverAnswering(string $raw): array
    {
        $server = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            echo parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT), "\n";
            $answer = stream_get_contents(STDIN);
            $client = stream_socket_accept($server, 10);
            stream_set_timeout($client, 10);
            $request = '';
            while (! str_contains($request, "\r\n\r\n") && ! feof($client)) {
                $request .= fread($client, 8192);
            }
            [$head, $body] = explode("\r\n\r\n", $request, 2) + ['', ''];
            $length = preg_match('/^content-length: *(\d+)/im', $head, $match) === 1 ? (int) $match[1] : 0;
            while (strlen($body) < $length && ! feof($client)) {
                $body .= fread($client, 8192);
            }
            @fwrite($client, $answer);
            fclose($client);
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $server], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $port = (int) fgets($pipes[1]);
        fwrite($pipes[0], $raw);
        fclose($pipes[0]);

        return [$process, $port];
    }

    /** @param  array<string, mixed>  $answers  what each receiver's push endpoint (https://<name>.example/ssf) answers, by name */
    private function receiversAnswerEach(array $answers): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(collect($answers)->mapWithKeys(fn (mixed $answer, string $name) => ["{$name}.example/ssf" => $answer])->all());
    }

    /** How many SETs were pushed to the named receiver. */
    private function pushesTo(string $name): int
    {
        return count(array_filter($this->sent(), fn (Request $request) => $request->url() === "https://{$name}.example/ssf"));
    }

    private function workEach(int $jobs): void
    {
        for ($worked = 0; $worked < $jobs; $worked++) {
            $this->work();
        }
    }

    private function receiversAnswer(mixed $answer): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*.example/ssf' => $answer]);
    }

    /** @return list<Request> the pushes made, in order */
    private function sent(): array
    {
        return array_values(array_map(fn (array $exchange) => $exchange[0], Http::recorded()->all()));
    }

    private function deliveryTo(Client $client): stdClass
    {
        return DB::table('lanyard_event_deliveries')->where('client_id', $client->id)->orderBy('id')->first() ?? $this->fail("Nothing is owed to {$client->name}.");
    }

    private function streamOf(Client $client): Stream
    {
        return app(Streams::class)->of($client) ?? $this->fail("{$client->name} has no stream.");
    }

    /** @return array{array<string, mixed>, array<string, mixed>} the header and claims, as signed */
    private function decode(string $jwt): array
    {
        [$header] = explode('.', $jwt);

        return [json_decode(self::base64UrlDecode($header), true), json_decode($this->rawClaims($jwt), true)];
    }

    private function rawClaims(string $jwt): string
    {
        return self::base64UrlDecode(explode('.', $jwt)[1]);
    }

    private function assertSignedWith(string $kid, string $jwt): void
    {
        [$header, $claims, $signature] = explode('.', $jwt);
        $publicKey = (string) app(SigningKeys::class)->published()->get($kid)?->public_key;

        $this->assertSame(1, openssl_verify("{$header}.{$claims}", self::base64UrlDecode($signature), $publicKey, OPENSSL_ALGO_SHA256));
    }

    private static function base64UrlDecode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function poll(Client $client, array $body = []): TestResponse
    {
        return $this->withToken($this->tokenFor($client))->postJson(route('lanyard.ssf.poll'), $body);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function verify(Client $client, array $body): TestResponse
    {
        return $this->withToken($this->tokenFor($client))->postJson(route('lanyard.ssf.verify'), $body);
    }

    /** @param  array<string, mixed>  $parameters */
    private function deliveries(array $parameters = []): string
    {
        $this->assertSame(0, Artisan::call('lanyard:deliveries', $parameters));

        return Artisan::output();
    }
}
