<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Tests\PremadeSigningKeys;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Creating a stream on a host whose app.timezone isn't UTC: the client's
 * token, whose expiry is stored in UTC, is live until that moment, neither
 * later west of UTC nor earlier east of it, as on a host in UTC (StreamsTest).
 */
final class StreamInTheHostsZoneTest extends TestCase
{
    /** The zone of the data set this test runs with, as a host's config would set it before Laravel boots. */
    protected function getApplicationTimezone($app)
    {
        $app['config']->set('app.timezone', $this->providedData()[0]);

        return $this->providedData()[0];
    }

    #[DataProvider('zones')]
    public function test_a_client_creates_its_stream_with_a_live_token(string $zone): void
    {
        $this->assertSame($zone, date_default_timezone_get());
        PremadeSigningKeys::install();
        // Frozen in the host's zone: Carbon 3.8, at the floors, reads a datetime cast in the frozen moment's zone.
        $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00:00', 'UTC')->setTimezone($zone));
        $secret = str_pad('app-secret', 48, '-');
        $app = app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'app',
            redirectUris: ['https://app.example/callback'],
            scopes: ['openid', 'ssf.read', 'ssf.manage'],
            clientCredentials: true,
            secret: $secret,
            access: ClientAccess::Everyone,
        ));

        $token = (string) $this->post(route('lanyard.token'), [
            'grant_type' => 'client_credentials',
            'client_id' => $app->id,
            'client_secret' => $secret,
            'scope' => 'ssf.read ssf.manage',
        ])->assertOk()->json('access_token');

        $this->travel(3599)->seconds();
        $this->withToken($token)->postJson(route('lanyard.ssf.stream.create'), [
            'delivery' => ['method' => 'urn:ietf:rfc:8936'],
            'events_requested' => [Streams::SESSION_REVOKED],
        ])->assertCreated();

        $this->assertSame(1, Stream::query()->where('client_id', $app->id)->count());
    }

    /** @return array<string, array{string}> */
    public static function zones(): array
    {
        return [
            'UTC' => ['UTC'],
            'west of UTC' => ['America/New_York'],
            'east of UTC' => ['Europe/Amsterdam'],
            'far east of UTC' => ['Asia/Tokyo'],
        ];
    }
}
