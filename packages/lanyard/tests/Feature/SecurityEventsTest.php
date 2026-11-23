<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Lanyard\SecurityEvents\LogoutDeliveryState;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;

final class SecurityEventsTest extends TestCase
{
    use SignsIn;

    public function test_an_ended_session_is_one_event_that_owes_each_of_its_apps_a_logout_token(): void
    {
        Http::fake(['*' => Http::response(status: 503)]);
        $app = $this->registerApp('app');
        $otherApp = $this->registerApp('other-app');
        $this->host()->signIn(User::fixture());
        $this->signInTo($app);
        $this->signInTo($otherApp);

        $this->host()->endTheHostsWay();

        $event = DB::table('lanyard_security_events')->sole();
        $this->assertSame([SecurityEvents::SESSION_ENDED, SecurityEvents::SESSION_TARGET], [$event->type, $event->target_type]);
        $this->assertSame(DB::table('lanyard_sessions')->value('id'), $event->idp_session_id);
        $this->assertSame(
            [$event->id, $event->id],
            DB::table('lanyard_event_deliveries')->where('status', LogoutDeliveryState::Pending)->pluck('event_id')->all(),
            'Both apps are owed a logout token by that event, still pending while they answer 503.',
        );
    }

    public function test_owing_the_apps_finds_each_sessions_event_through_an_index(): void
    {
        // One lookup per row owed, while the ended sessions are locked: a
        // scan of a week of events each time would hold the locks for seconds.
        $this->assertTrue(Schema::hasIndex('lanyard_security_events', ['idp_session_id', 'type']));
    }

    public function test_removing_access_logs_the_person_out_of_that_app_in_every_session_and_nowhere_else(): void
    {
        Http::fake(['*' => Http::response(status: 503)]);
        $user = User::fixture();
        $app = $this->registerApp('app');
        $otherApp = $this->registerApp('other-app');
        $this->host()->signIn($user);
        $first = $this->signInTo($app);
        $other = $this->signInTo($otherApp);
        $this->host()->signIn($user);
        $second = $this->signInTo($app);

        app(SecurityEvents::class)->accessRemoved((string) $user->id, $app);

        $this->assertEqualsCanonicalizing([$first['sid'], $second['sid']], $this->logoutTokenSids($app));
        $this->assertSame([], $this->logoutTokenSids($otherApp));
        $this->withToken($first['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        $this->withToken($second['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        $this->withToken($other['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();

        $event = DB::table('lanyard_security_events')->sole();
        $this->assertSame(
            [SecurityEvents::ACCESS_REMOVED, SecurityEvents::GRANT_TARGET, (string) $user->id, $app->id, null],
            [$event->type, $event->target_type, $event->user_id, $event->client_id, $event->idp_session_id],
        );
    }

    public function test_signing_in_again_while_the_logout_token_is_still_owed_gets_a_new_sid(): void
    {
        Http::fake(['*' => Http::response(status: 503)]);
        $user = User::fixture();
        $app = $this->registerApp('app');
        $this->host()->signIn($user);
        $before = $this->signInTo($app);
        app(SecurityEvents::class)->accessRemoved((string) $user->id, $app);

        $again = $this->signInTo($app);

        $this->assertNotSame($before['sid'], $again['sid']);
        $this->assertSame(1, DB::table('lanyard_event_deliveries')->join('lanyard_session_clients', 'lanyard_session_clients.id', '=', 'session_client_id')->where('sid', $before['sid'])->where('status', LogoutDeliveryState::Pending)->count());
    }

    public function test_pruning_the_event_of_a_failed_logout_token_never_brings_its_old_sid_back(): void
    {
        Http::fake(['*' => Http::response(status: 400)]);
        $user = User::fixture();
        $app = $this->registerApp('app');
        $this->host()->signIn($user);
        $this->signInTo($app);
        app(SecurityEvents::class)->accessRemoved((string) $user->id, $app);
        $again = $this->signInTo($app);
        $this->assertSame('failed', DB::table('lanyard_event_deliveries')->value('status'));

        $this->assertSame(1, app(SecurityEvents::class)->prune(now()->addSecond()));

        // Its ended row goes with it where foreign keys are on (Testbench's SQLite has them off).
        $this->assertSame([$again['sid']], DB::table('lanyard_session_clients')->whereNull('security_event_id')->pluck('sid')->all());
    }

    public function test_an_event_owes_one_logout_token_per_session_row_and_one_delivery_per_client_on_each_signals_channel(): void
    {
        Http::fake(['*' => Http::response(status: 503)]);
        $app = $this->registerApp('app');
        $this->host()->signIn(User::fixture());
        $this->signInTo($app);
        $this->host()->endTheHostsWay();
        $owed = (array) DB::table('lanyard_event_deliveries')->sole(['event_id', 'client_id', 'channel', 'session_client_id', 'status']);
        $signal = fn (string $channel) => [...$owed, 'channel' => $channel, 'session_client_id' => null];

        $this->assertThrows(fn () => $this->deliver($owed), UniqueConstraintViolationException::class);

        $this->deliver($signal('ssf_push'));
        $this->deliver($signal('ssf_poll'));
        $this->assertThrows(fn () => $this->deliver($signal('ssf_push')), UniqueConstraintViolationException::class);
        $this->assertSame(3, DB::table('lanyard_event_deliveries')->count());
    }

    /** @param  array<string, mixed>  $delivery */
    private function deliver(array $delivery): void
    {
        // A savepoint of its own: a refused insert aborts PostgreSQL's transaction around the test.
        DB::transaction(fn () => DB::table('lanyard_event_deliveries')->insert($delivery));
    }
}
