<?php

namespace Tests\Feature\Oidc;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lanyard\Models\AuthCode;
use Lanyard\SecurityEvents\LogoutDeliveries;
use Lanyard\SecurityEvents\LogoutDeliveryState;
use Lanyard\SecurityEvents\SecurityEvents;

/**
 * lanyard:prune: an IdP session goes a week after it ended, once every client's
 * logout token is delivered or failed, taking what is left of its deliveries
 * with it; a code's OpenID Connect context goes once nothing can redeem the
 * code. Scheduled hourly, next to Passport's purge of expired tokens.
 */
class PruneTest extends OidcTestCase
{
    public function test_an_ended_session_goes_a_week_after_it_ended_once_its_logout_tokens_are_delivered_or_failed()
    {
        $live = $this->idpSession(endedDaysAgo: null, createdDaysAgo: 30, deliveries: [null]);
        $delivered = $this->idpSession(endedDaysAgo: 8);
        $failed = $this->idpSession(endedDaysAgo: 8, deliveries: [LogoutDeliveryState::Failed]);
        $stillOwed = $this->idpSession(endedDaysAgo: 8, deliveries: [LogoutDeliveryState::Failed, LogoutDeliveryState::Pending]);
        $recent = $this->idpSession(endedDaysAgo: 6, deliveries: [LogoutDeliveryState::Failed]);

        $this->artisan('lanyard:prune')->assertSuccessful();

        $this->assertEqualsCanonicalizing([$live, $stillOwed, $recent], DB::table('lanyard_sessions')->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$live, $stillOwed, $stillOwed, $recent], DB::table('lanyard_session_clients')->pluck('idp_session_id')->all());
        $this->assertNotContains($delivered, DB::table('lanyard_sessions')->pluck('id'));
        $this->assertNotContains($failed, DB::table('lanyard_session_clients')->pluck('idp_session_id'));
    }

    public function test_how_long_an_ended_session_is_kept_can_be_given()
    {
        $session = $this->idpSession(endedDaysAgo: 2, deliveries: [LogoutDeliveryState::Failed]);

        $this->artisan('lanyard:prune', ['--hours' => 72])->assertSuccessful();
        $this->assertTrue(DB::table('lanyard_sessions')->where('id', $session)->exists());

        $this->artisan('lanyard:prune', ['--hours' => 24])->assertSuccessful();
        $this->assertFalse(DB::table('lanyard_sessions')->where('id', $session)->exists());
        $this->assertFalse(DB::table('lanyard_session_clients')->where('idp_session_id', $session)->exists());
    }

    public function test_the_context_of_a_code_goes_once_nothing_can_redeem_it()
    {
        $this->signedIn()->codeFor();
        $expired = AuthCode::query()->sole();
        $fresh = $this->codeFor();

        // League dates codes by the system clock, which travel() doesn't move.
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->artisan('lanyard:prune')->assertSuccessful();
        $this->assertNotNull($this->contextOf($expired->id), 'A redemption that opened the code in time may still be reading it');

        $expired->forceFill(['expires_at' => now()->subMinutes(6)])->save();
        $this->artisan('lanyard:prune')->assertSuccessful();

        $this->assertNull($this->contextOf($expired->id));
        $this->assertTrue(AuthCode::query()->whereKey($expired->id)->exists(), 'The row is Passport\'s purge\'s to delete');
        $this->exchange($fresh)->assertOk();
    }

    public function test_pruning_runs_hourly_on_one_server_next_to_passports_purge_of_expired_tokens()
    {
        $prune = $this->scheduled('lanyard:prune');
        $this->assertSame('0 * * * *', $prune->expression);
        $this->assertTrue($prune->onOneServer);

        // Not revoked ones: a redeemed code is revoked at once, and its row is
        // still read for the ID token and to catch a second redemption.
        $purge = $this->scheduled('lanyard:purge');
        $this->assertStringEndsWith('lanyard:purge --expired', (string) $purge->command);
        $this->assertSame('0 * * * *', $purge->expression);
        $this->assertTrue($purge->onOneServer);
    }

    /** @param  list<LogoutDeliveryState|null>  $deliveries  one session-client row each, null for a live session's */
    private function idpSession(?int $endedDaysAgo, int $createdDaysAgo = 9, array $deliveries = []): string
    {
        $id = Str::random(40);
        $ended = $endedDaysAgo !== null;

        DB::table('lanyard_sessions')->insert([
            'id' => $id,
            'handle_hash' => $ended ? null : hash('sha256', Str::random(40)),
            'encrypted_handle' => null,
            'authenticated_at' => now()->subDays($createdDaysAgo)->getTimestamp(),
            'ended_at' => $ended ? now()->subDays($endedDaysAgo) : null,
            'created_at' => now()->subDays($createdDaysAgo),
            'updated_at' => $ended ? now()->subDays($endedDaysAgo) : now()->subDays($createdDaysAgo),
        ]);

        $eventId = (string) Str::ulid();

        if ($ended) {
            DB::table('lanyard_security_events')->insert([
                'id' => $eventId,
                'type' => SecurityEvents::SESSION_ENDED,
                'target_type' => SecurityEvents::SESSION_TARGET,
                'idp_session_id' => $id,
                'txn' => (string) Str::uuid(),
                'occurred_at' => now()->subDays($endedDaysAgo),
                'created_at' => now()->subDays($endedDaysAgo),
            ]);
        }

        foreach ($deliveries as $state) {
            $clientId = $this->makeClient('App '.Str::random(4), 'https://'.Str::lower(Str::random(8)).'.test')->id;
            $sessionClientId = DB::table('lanyard_session_clients')->insertGetId([
                'idp_session_id' => $id,
                'client_id' => $clientId,
                'sid' => Str::random(43),
                'sub' => Str::random(43),
                'security_event_id' => $state === null ? null : $eventId,
                'created_at' => now()->subDays($createdDaysAgo),
                'updated_at' => now(),
            ]);

            if ($state !== null) {
                DB::table('lanyard_event_deliveries')->insert([
                    'event_id' => $eventId,
                    'client_id' => $clientId,
                    'channel' => LogoutDeliveries::CHANNEL,
                    'session_client_id' => $sessionClientId,
                    'status' => $state,
                    'jti' => (string) Str::uuid(),
                    'attempts' => 1,
                    'created_at' => now()->subDays($createdDaysAgo),
                    'updated_at' => now(),
                ]);
            }
        }

        return $id;
    }

    private function contextOf(string $codeId): mixed
    {
        return AuthCode::query()->whereKey($codeId)->value('context');
    }

    private function scheduled(string $command): Event
    {
        $event = collect(app(Schedule::class)->events())->first(fn (Event $event) => str_contains((string) $event->command, $command));
        $this->assertNotNull($event, "{$command} isn't scheduled");

        return $event;
    }
}
