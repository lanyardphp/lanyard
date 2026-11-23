<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Expiries;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;

/**
 * Expiries as admins write them (Lanyard\Access\Expiries): anything Carbon
 * parses, read on the injected clock, kept in the clock's zone (UTC here; a
 * host in another zone is ExpiryInTheHostsZoneTest) to the second, and only
 * ever in the future.
 */
final class ExpiriesTest extends TestCase
{
    #[DataProvider('expiries')]
    public function test_an_expiry_is_anything_carbon_parses_read_on_the_clock_and_kept_in_its_zone(string|DateTimeImmutable $given, string $expected): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00:00.250', 'UTC'));

        $this->assertSame($expected, app(Expiries::class)->parse($given)?->format('Y-m-d H:i:s.u e'));
    }

    /** @return array<string, array{string|DateTimeImmutable, string}> */
    public static function expiries(): array
    {
        return [
            'a moment in UTC' => ['2026-12-01T09:00:00Z', '2026-12-01 09:00:00.000000 UTC'],
            'a moment with an offset' => ['2026-12-01T10:00:00+01:00', '2026-12-01 09:00:00.000000 UTC'],
            'a moment in a named zone' => ['2026-12-01 09:00 America/New_York', '2026-12-01 14:00:00.000000 UTC'],
            'a time from now' => ['+1 hour', '2026-11-22 11:00:00.000000 UTC'],
            'in words' => ['tomorrow 9:00', '2026-11-23 09:00:00.000000 UTC'],
            'a date of the host\'s own' => [new DateTimeImmutable('2026-12-01 10:00:00.75', new DateTimeZone('Europe/Amsterdam')), '2026-12-01 09:00:00.000000 UTC'],
        ];
    }

    public function test_no_expiry_is_none(): void
    {
        $this->assertNull(app(Expiries::class)->parse(null));
    }

    public function test_a_time_from_now_is_read_on_a_clock_the_host_binds(): void
    {
        $this->app->instance(ClockInterface::class, new class implements ClockInterface
        {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2031-02-03 04:05:06', new DateTimeZone('UTC'));
            }
        });

        $this->assertSame('2031-02-03 05:05:06', app(Expiries::class)->parse('+1 hour')?->format('Y-m-d H:i:s'));
    }

    public function test_an_expiry_has_to_be_in_the_future_to_the_second(): void
    {
        $this->freezeSecond();
        $expiries = app(Expiries::class);

        $this->assertEquals(now()->addSecond(), $expiries->parse('+1 second'));
        $this->assertRefused('The expiry (expires) has to be in the future, and '.now()->toIso8601ZuluString().' isn\'t.', fn () => $expiries->parse('now'));
        $this->assertRefused('The expiry (expires) has to be in the future, and '.now()->toIso8601ZuluString().' isn\'t.', fn () => $expiries->parse(now()->addMillisecond()));
        $this->assertRefused('The expiry (expires) has to be in the future, and 2026-01-01T00:00:00Z isn\'t.', fn () => $expiries->parse('2026-01-01T00:00:00Z'));
    }

    #[DataProvider('notTimes')]
    public function test_an_expiry_that_isnt_a_time_is_refused(string $given): void
    {
        $this->assertRefused("The expiry (expires) \"{$given}\" isn't a time: give a moment, such as \"2026-12-01T09:00:00Z\", or a time from now, such as \"+1 hour\".", fn () => app(Expiries::class)->parse($given));
    }

    /** @return array<string, array{string}> */
    public static function notTimes(): array
    {
        return ['empty' => [''], 'a word' => ['soon'], 'a day that isn\'t' => ['next blursday'], 'a date that never was' => ['2026-13-45']];
    }

    public function test_a_refusal_names_what_the_caller_calls_it(): void
    {
        try {
            app(Expiries::class)->parse('soon', '--expires');
            $this->fail('Not refused.');
        } catch (ValidationException $refusal) {
            $this->assertSame(['--expires'], array_keys($refusal->errors()));
            $this->assertStringContainsString('(--expires)', $refusal->errors()['--expires'][0]);
        }
    }

    public function test_an_expiry_is_stored_in_the_clocks_zone(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00:00', 'UTC'));
        $ada = User::fixture('Ada');
        app(Groups::class)->create('staff', null, null);

        app(Members::class)->add('staff', $ada->email, '2026-12-01T10:00:00+01:00', null);

        $this->assertSame('2026-12-01 09:00:00', DB::table('lanyard_group_members')->value('expires_at'));
    }

    private function assertRefused(string $message, callable $parse): void
    {
        try {
            $parse();
            $this->fail('Not refused.');
        } catch (ValidationException $refusal) {
            $this->assertSame(['expires' => [$message]], $refusal->errors());
        }
    }
}
