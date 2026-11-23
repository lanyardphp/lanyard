<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Lanyard\Models\Client;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use stdClass;

/** lanyard:deliveries lists the logout tokens clients never took, and sends them again. */
final class DeliveriesCommandTest extends TestCase
{
    use SignsIn;

    private Client $refusing;

    private Client $down;

    protected function setUp(): void
    {
        parent::setUp();

        $this->refusing = $this->registerApp('refusing');
        $this->down = $this->registerApp('down');
        $this->answer(refusing: Http::response('', 400), down: Http::response('down', 503));

        $this->host()->signIn(User::fixture());
        $this->signInTo($this->refusing);
        $this->signInTo($this->down);
        $this->host()->endTheHostsWay();
    }

    public function test_it_lists_the_failed_deliveries_and_nothing_still_owed(): void
    {
        $output = $this->deliveries();

        $failed = $this->deliveryTo($this->refusing);
        foreach ([(string) $failed->id, "refusing ({$this->refusing->id})", 'session.ended', 'status code 400', $failed->updated_at] as $shown) {
            $this->assertStringContainsString($shown, $output);
        }
        $this->assertStringNotContainsString($this->down->id, $output, 'A delivery still being tried is not failed.');
    }

    public function test_retry_sends_them_again_with_the_same_jti_and_every_attempt_ahead_of_them(): void
    {
        $refusedJti = $this->deliveryTo($this->refusing)->jti;
        $this->answer(refusing: Http::response('', 400), down: Http::response('down', 503));

        $this->assertStringContainsString('Sending 1 logout tokens again.', $this->deliveries(['--retry' => true]));

        $retried = $this->deliveryTo($this->refusing);
        $this->assertSame(['failed', 1], [$retried->status, (int) $retried->attempts], 'Refused again, on the first of a new set of attempts.');
        $this->assertSame([$refusedJti], $this->sentJtis());

        $this->answer(refusing: Http::response('', 204), down: Http::response('down', 503));
        $this->deliveries(['--retry' => true]);

        $this->assertNull($this->deliveryTo($this->refusing), 'Delivered.');
    }

    public function test_it_takes_only_the_deliveries_and_the_client_it_is_given(): void
    {
        $this->answer(refusing: Http::response('', 400), down: Http::response('', 401));
        $this->travel(20)->minutes();
        $this->assertSame(0, Artisan::call('lanyard:sweep'));
        $unauthorized = $this->deliveryTo($this->down);

        $this->assertStringNotContainsString($this->refusing->id, $this->deliveries(['--client' => $this->down->id]));

        $this->answer(refusing: Http::response('', 204), down: Http::response('', 204));
        $this->deliveries(['id' => [(string) $unauthorized->id], '--retry' => true]);

        $this->assertNull($this->deliveryTo($this->down));
        $this->assertSame('failed', $this->deliveryTo($this->refusing)?->status);
    }

    public function test_an_id_that_isnt_a_failed_delivery_is_refused_and_nothing_is_sent(): void
    {
        $stillOwed = $this->deliveryTo($this->down);
        $failed = $this->deliveryTo($this->refusing);
        $this->answer(refusing: Http::response('', 204), down: Http::response('', 204));

        $this->assertStringContainsString(
            "No failed delivery has the ID {$stillOwed->id}, abc.",
            $this->deliveries(['id' => [(string) $failed->id, (string) $stillOwed->id, 'abc'], '--retry' => true], exitCode: 1),
        );

        Http::assertNothingSent();
        $this->assertSame('failed', $this->deliveryTo($this->refusing)?->status);
    }

    public function test_it_says_so_when_nothing_failed(): void
    {
        DB::table('lanyard_event_deliveries')->where('status', 'failed')->delete();

        $this->assertStringContainsString('No back-channel logout delivery has failed.', $this->deliveries());
    }

    private function answer(mixed $refusing, mixed $down): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['refusing.example/backchannel' => $refusing, 'down.example/backchannel' => $down]);
    }

    /** @param  array<string, mixed>  $parameters */
    private function deliveries(array $parameters = [], int $exitCode = 0): string
    {
        $this->assertSame($exitCode, Artisan::call('lanyard:deliveries', $parameters));

        return Artisan::output();
    }

    private function deliveryTo(Client $client): ?stdClass
    {
        return DB::table('lanyard_event_deliveries')->where('client_id', $client->id)->first();
    }
}
