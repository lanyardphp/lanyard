<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Reports\AppUsage;
use Lanyard\Reports\ClientUsage;
use Lanyard\Subjects\Subjects;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * App usage (Lanyard\Reports\AppUsage): for each client, the people who
 * signed in to it with an ID token, the first and the latest of those sign
 * ins, and how many signed in there in the last 30 days, on the injected
 * clock, whatever the host's app.timezone.
 */
final class AppUsageTest extends TestCase
{
    use SignsIn;

    /** The zone of the data set this test runs with, as a host's config would set it before Laravel boots. */
    protected function getApplicationTimezone($app)
    {
        $app['config']->set('app.timezone', $this->providedData()[0]);

        return $this->providedData()[0];
    }

    /**
     * Thirty days before now is 2026-12-01 09:00:00 UTC. Payroll: Eve, since
     * deleted, and Ada before then, Ada again on the 20th; Di a second
     * before then and Bob at then. Wiki: Cy before then, whose refresh after
     * it is no sign in. Chat: Ada, who may no longer use it. Desk: nobody.
     */
    #[DataProvider('zones')]
    public function test_each_clients_people_first_and_latest_sign_in_and_those_active_in_the_last_30_days(string $zone): void
    {
        $this->assertSame($zone, date_default_timezone_get());
        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        $this->at('2026-11-20 09:00:00', $zone);
        [$payroll, $wiki, $chat] = [$this->registerApp('payroll'), $this->registerApp('wiki'), $this->registerApp('chat')];
        $this->registerApp('desk');
        app(Clients::class)->setRefreshTokens($wiki, true);
        app(Assignments::class)->setAccess($chat, ClientAccess::Assigned, null);
        [$ada, $bob, $cy, $di, $eve] = array_map(User::fixture(...), ['Ada', 'Bob', 'Cy', 'Di', 'Eve']);
        app(Assignments::class)->assignPerson($chat, $ada->email, null, null);
        $this->signIn($eve, $payroll);
        $this->signIn($ada, $payroll);

        $this->at('2026-11-25 09:00:00', $zone);
        $this->host()->signIn($cy);
        $refreshToken = (string) $this->redeem($wiki, $this->codeFor($wiki))->assertOk()->json('refresh_token');

        $this->at('2026-12-01 08:59:59', $zone);
        $this->signIn($di, $payroll);
        $this->travel(1)->second();
        $this->signIn($bob, $payroll);

        $this->at('2026-12-05 09:00:00', $zone);
        $this->post(route('lanyard.token'), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $wiki->id,
            'client_secret' => $this->secretOf('wiki'),
        ])->assertOk()->assertJsonStructure(['id_token']);

        $this->at('2026-12-20 09:00:00', $zone);
        $this->signIn($ada, $payroll);

        $this->at('2026-12-24 09:00:00', $zone);
        $this->signIn($ada, $chat);
        app(Assignments::class)->unassignPerson($chat, $ada->email, null);

        $this->at('2026-12-31 09:00:00', $zone);
        app(Subjects::class)->forget((string) $eve->getKey());

        $expected = [
            $payroll->id => [$payroll->id, 3, '2026-11-20 09:00:00 UTC', '2026-12-20 09:00:00 UTC', 2],
            $wiki->id => [$wiki->id, 1, '2026-11-25 09:00:00 UTC', '2026-11-25 09:00:00 UTC', 0],
            $chat->id => [$chat->id, 1, '2026-12-24 09:00:00 UTC', '2026-12-24 09:00:00 UTC', 1],
        ];
        ksort($expected);
        $this->assertSame($expected, array_map(fn (ClientUsage $usage) => [
            $usage->clientId,
            $usage->people,
            $usage->firstSignInAt->format('Y-m-d H:i:s e'),
            $usage->lastSignInAt->format('Y-m-d H:i:s e'),
            $usage->active,
        ], app(AppUsage::class)->perClient()));
    }

    /** @return array<string, array{string}> */
    public static function zones(): array
    {
        return [
            'a host in UTC' => ['UTC'],
            'a host east of UTC' => ['Asia/Tokyo'],
            'a host west of UTC' => ['America/New_York'],
        ];
    }

    /** Frozen at the moment, in the host's zone (Carbon at the floors reads a time in the frozen moment's zone). */
    private function at(string $utc, string $zone): void
    {
        $this->travelTo(CarbonImmutable::parse($utc, 'UTC')->setTimezone($zone));
    }

    /** @return list<array{access_token: string, sid: string}> */
    private function signIn(User $user, Client ...$clients): array
    {
        $this->host()->signIn($user);

        return array_map(fn (Client $client) => $this->signInTo($client), array_values($clients));
    }
}
