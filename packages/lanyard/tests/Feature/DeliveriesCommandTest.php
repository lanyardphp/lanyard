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
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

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

    public function test_what_a_receiver_answered_and_its_name_are_printed_as_data_on_one_row(): void
    {
        $this->assertSame('failed', $this->deliveryTo($this->refusing)?->status);
        $sent = "e\e]0;TITLE\x07\e[1A\e[2K\r| 777 | forged |\n<fg=red>TAG</>\u{202E}x";
        DB::table('lanyard_event_deliveries')->where('client_id', $this->refusing->id)->update(['last_error' => $sent]);
        Client::query()->whereKey($this->refusing->id)->update(['name' => "<bg=red>refusing</>\e[8m"]);

        foreach ([$this->deliveries(), $this->decorated()] as $output) {
            $this->assertDoesNotMatchRegularExpression('/[\x00-\x09\x0B-\x1F\x7F\x{202E}]/u', preg_replace('/\e\[[0-9;]*m/', '', $output), 'Nothing but the table\'s own line breaks and colours reaches the terminal.');
            $this->assertStringContainsString('e\u{001B}]0;TITLE\u{0007}\u{001B}[1A\u{001B}[2K\u{000D}| 777 | forged |\u{000A}<fg=red>TAG</>\u{202E}x', $output);
            $this->assertStringContainsString("<bg=red>refusing</>\\u{001B}[8m ({$this->refusing->id})", $output);
            $this->assertCount(5, array_filter(explode("\n", $output)), 'A header, one row and three borders.');
        }
    }

    public function test_a_long_error_is_cut_to_200_columns_once_its_code_points_are_spelled_out(): void
    {
        DB::table('lanyard_event_deliveries')->where('client_id', $this->refusing->id)->update(['last_error' => str_repeat("\n", 100).str_repeat('x', 400)]);

        $output = $this->deliveries();

        $this->assertStringContainsString(' '.str_repeat('\u{000A}', 24).'\u{000A…'." |\n", $output);
        $this->assertStringNotContainsString('x', $output, 'What a long error says past the cut can\'t wrap into place as a row of its own.');
    }

    public function test_a_back_channel_answers_line_breaks_and_markup_stay_in_its_row(): void
    {
        DB::table('lanyard_event_deliveries')->delete();
        $this->answer(refusing: Http::response("ok\n| 777 | forged |\n<fg=red>TAG</>", 400), down: Http::response('', 204));
        $this->host()->signIn(User::fixture());
        $this->signInTo($this->refusing);
        $this->host()->endTheHostsWay();

        $output = $this->deliveries();

        $this->assertStringContainsString('status code 400:\u{000A}ok\u{000A}| 777 | forged |\u{000A}<fg=red>TAG</>', $output);
        $this->assertCount(5, array_filter(explode("\n", $output)));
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

    /** The table as a terminal that shows colours gets it. */
    private function decorated(): string
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        $this->assertSame(0, Artisan::call('lanyard:deliveries', [], $output));

        return $output->fetch();
    }

    private function deliveryTo(Client $client): ?stdClass
    {
        return DB::table('lanyard_event_deliveries')->where('client_id', $client->id)->first();
    }
}
