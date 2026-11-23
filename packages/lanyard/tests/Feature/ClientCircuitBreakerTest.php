<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Lanyard\Models\Client;
use Lanyard\SecurityEvents\SendLogoutToken;
use Lanyard\SecurityEvents\ThrottlePerClient;
use Lanyard\Tests\DeliversLogoutTokens;
use Lanyard\Tests\TestCase;

/**
 * Deliveries to a client that keeps failing wait, instead of each holding a
 * worker for a timeout, and spend none of their attempts while they wait.
 * Other clients' deliveries go on.
 */
final class ClientCircuitBreakerTest extends TestCase
{
    use DeliversLogoutTokens;

    private Client $down;

    protected function setUp(): void
    {
        parent::setUp();

        $this->down = $this->registerApp('down');
    }

    public function test_failures_within_the_window_hold_back_the_clients_other_deliveries_while_other_clients_go_on(): void
    {
        $up = $this->registerApp('up');
        $this->answer(['down' => Http::response('down', 503), 'up' => Http::response('', 204)]);
        $this->endSessionsWith($this->down, ThrottlePerClient::FAILURES + 1);
        $this->endSessionsWith($up, 1);

        $this->workEach(ThrottlePerClient::FAILURES);
        $this->assertSame(ThrottlePerClient::FAILURES, $this->sentTo($this->down));

        $this->work();
        $heldBack = last($this->deliveriesTo($this->down));
        $this->assertSame(ThrottlePerClient::FAILURES, $this->sentTo($this->down), 'Held back, not sent.');
        $this->assertSame(['pending', 0], [$heldBack->status, (int) $heldBack->attempts], 'No attempt spent waiting.');

        $this->work();
        $this->assertSame(1, $this->sentTo($up));
        $this->assertSame([], $this->deliveriesTo($up), 'Delivered.');

        $this->answer(['down' => Http::response('', 204)]);
        $this->travel(ThrottlePerClient::WINDOW_SECONDS + 5)->seconds();
        $this->workEach(ThrottlePerClient::FAILURES + 1);
        $this->assertSame([], $this->deliveriesTo($this->down), 'Every delivery, the held-back one too, is sent once the window is over.');
    }

    public function test_a_client_asking_to_slow_down_counts_toward_it(): void
    {
        $this->answer(['down' => Http::response('slow down', 429)]);
        $this->endSessionsWith($this->down, ThrottlePerClient::FAILURES + 1);

        $this->workEach(ThrottlePerClient::FAILURES + 1);

        $this->assertSame(ThrottlePerClient::FAILURES, $this->sentTo($this->down), 'The eleventh is held back.');
    }

    public function test_an_answer_from_the_client_closes_it_again(): void
    {
        $this->answer(['down' => Http::sequence(array_fill(0, ThrottlePerClient::FAILURES - 1, Http::response('down', 503)))
            ->push('', 204)
            ->whenEmpty(Http::response('down', 503))]);
        $this->endSessionsWith($this->down, ThrottlePerClient::FAILURES + 2);

        $this->workEach(ThrottlePerClient::FAILURES + 2);

        $this->assertSame(ThrottlePerClient::FAILURES + 2, $this->sentTo($this->down), 'Nine failures, an answer, then two more failures: never ten in a row.');
    }

    public function test_a_deliverys_last_failed_attempt_doesnt_close_it(): void
    {
        $this->answer(['down' => Http::response('down', 503)]);
        $this->endSessionsWith($this->down, ThrottlePerClient::FAILURES + 2);
        $tenth = $this->deliveriesTo($this->down)[ThrottlePerClient::FAILURES - 1];
        DB::table('lanyard_event_deliveries')->where('id', $tenth->id)->update(['attempts' => SendLogoutToken::ATTEMPTS - 1]);

        $this->workEach(ThrottlePerClient::FAILURES + 2);

        $this->assertSame('failed', DB::table('lanyard_event_deliveries')->where('id', $tenth->id)->value('status'));
        $this->assertSame(0, (int) last($this->deliveriesTo($this->down))->attempts, 'Still held back after that delivery failed for good.');
    }

    public function test_the_sweep_leaves_a_held_back_clients_deliveries_to_their_jobs(): void
    {
        $this->answer(['down' => Http::response('down', 503)]);
        $this->endSessionsWith($this->down, 1);
        $this->work();
        DB::table('jobs')->delete();
        $this->travel(20)->minutes();

        $this->endSessionsWith($this->down, ThrottlePerClient::FAILURES);
        $this->workEach(ThrottlePerClient::FAILURES);
        $this->sweep();
        $this->assertSame(ThrottlePerClient::FAILURES, DB::table('jobs')->count(), 'The lost delivery waits while the client is held back.');

        $this->travel(ThrottlePerClient::WINDOW_SECONDS)->seconds();
        $this->sweep();
        $this->assertSame(ThrottlePerClient::FAILURES + 1, DB::table('jobs')->count(), 'Sent again once it no longer is.');
    }

    /** @param  array<string, mixed>  $answers  what each client's back-channel endpoint answers, by client name */
    private function answer(array $answers): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(collect($answers)->mapWithKeys(fn (mixed $answer, string $name) => ["{$name}.example/backchannel" => $answer])->all());
    }

    private function workEach(int $jobs): void
    {
        for ($worked = 0; $worked < $jobs; $worked++) {
            $this->work();
        }
    }
}
