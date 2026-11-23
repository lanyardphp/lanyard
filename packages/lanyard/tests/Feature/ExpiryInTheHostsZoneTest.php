<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use Lanyard\Access\Access;
use Lanyard\Access\Assignments;
use Lanyard\Access\ExpiredAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Expiries on a host whose app.timezone isn't UTC: access ends at the
 * moment it was given until, neither later west of UTC nor earlier east of
 * it, and the sweep ends it then, as on a host in UTC (AccessTest, SweepTest).
 */
final class ExpiryInTheHostsZoneTest extends TestCase
{
    /** The zone of the data set this test runs with, as a host's config would set it before Laravel boots. */
    protected function getApplicationTimezone($app)
    {
        $app['config']->set('app.timezone', $this->providedData()[0]);

        return $this->providedData()[0];
    }

    /** @param  'membership'|'assignment'  $expiring */
    #[DataProvider('zonesAndPaths')]
    public function test_access_ends_at_its_expiry_and_the_sweep_ends_it_then(string $zone, string $expiring): void
    {
        $this->assertSame($zone, date_default_timezone_get());
        // Frozen in the host's zone: Carbon 3.8, at the floors, reads a datetime cast in the frozen moment's zone.
        $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00:00', 'UTC')->setTimezone($zone));
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback']));
        $ada = User::fixture('Ada');
        app(Groups::class)->create('staff', null, null);

        if ($expiring === 'membership') {
            app(Members::class)->add('staff', $ada->email, '+1 hour', null);
            app(Assignments::class)->assignGroup($client, 'staff', null, null);
        } else {
            app(Assignments::class)->assignPerson($client, $ada->email, '+1 hour', null);
        }

        $this->assertTrue($this->expiryOf($expiring)->equalTo(CarbonImmutable::parse('2026-11-22 11:00:00', 'UTC')), 'the expiry reads back as the moment it was given');

        $this->travel(3599)->seconds();
        app(ExpiredAccess::class)->end();
        $this->assertTrue(app(Access::class)->mayUse((string) $ada->getKey(), $client), 'a second before its expiry');
        $this->assertNull($this->endedAt($expiring), 'the sweep a second before its expiry');

        $this->travel(1)->second();
        $this->assertFalse(app(Access::class)->mayUse((string) $ada->getKey(), $client), 'at its expiry');
        app(ExpiredAccess::class)->end();
        $this->assertTrue($this->endedAt($expiring)?->equalTo(CarbonImmutable::parse('2026-11-22 11:00:00', 'UTC')), 'the sweep at its expiry');
    }

    /** @return array<string, array{string, 'membership'|'assignment'}> */
    public static function zonesAndPaths(): array
    {
        return [
            'a membership, west of UTC' => ['America/New_York', 'membership'],
            'a membership, east of UTC' => ['Europe/Amsterdam', 'membership'],
            'an assignment, west of UTC' => ['America/Los_Angeles', 'assignment'],
            'an assignment, east of UTC' => ['Asia/Tokyo', 'assignment'],
        ];
    }

    /** @param  'membership'|'assignment'  $path */
    private function expiryOf(string $path): CarbonImmutable
    {
        return CarbonImmutable::instance($this->row($path)->expires_at ?? $this->fail('No expiry stored.'));
    }

    /** @param  'membership'|'assignment'  $path */
    private function endedAt(string $path): ?CarbonImmutable
    {
        $endedAt = $this->row($path)->ended_at;

        return $endedAt === null ? null : CarbonImmutable::instance($endedAt);
    }

    /** @param  'membership'|'assignment'  $path */
    private function row(string $path): GroupMember|ClientAssignment
    {
        return $path === 'membership' ? GroupMember::query()->sole() : ClientAssignment::query()->whereNotNull('user_id')->sole();
    }
}
