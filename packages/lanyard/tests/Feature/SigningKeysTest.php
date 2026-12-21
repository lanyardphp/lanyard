<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event as Events;
use Lanyard\Models\SigningKey;
use Lanyard\Signing\RotationTooSoon;
use Lanyard\Signing\SigningKeys;
use Lanyard\Signing\SigningKeyState;
use Lanyard\Tests\TestCase;

final class SigningKeysTest extends TestCase
{
    public function test_rotating_publishes_the_current_the_next_and_the_retired_key(): void
    {
        Artisan::call('lanyard:keys:rotate');
        $first = $this->kidIn(SigningKeyState::Current);
        $next = $this->kidIn(SigningKeyState::Next);

        Artisan::call('lanyard:keys:rotate');

        $this->assertSame($next, $this->kidIn(SigningKeyState::Current));
        $this->assertSame([$next, $this->kidIn(SigningKeyState::Next), $first], $this->publishedKids());
    }

    public function test_if_missing_makes_the_first_keys_and_then_leaves_them_alone(): void
    {
        Artisan::call('lanyard:keys:rotate', ['--if-missing' => true]);
        $current = $this->kidIn(SigningKeyState::Current);
        $next = $this->kidIn(SigningKeyState::Next);

        $this->assertSame(0, Artisan::call('lanyard:keys:rotate', ['--if-missing' => true]));

        $this->assertStringContainsString('Signing keys exist already', Artisan::output());
        $this->assertSame([$current, $next], $this->publishedKids());
    }

    /**
     * An owner rotates from the console half an hour before the monthly
     * rotation: what the schedule runs then waits until relying parties that
     * cached the JWKS just before the console's rotation have the next key.
     */
    public function test_the_scheduled_rotation_waits_until_the_next_key_has_been_published_for_the_jwks_max_age(): void
    {
        $this->travelTo('2026-11-01 00:00:00');
        Artisan::call('lanyard:keys:rotate');
        $this->travelTo('2026-11-30 23:30:00');
        app(SigningKeys::class)->rotate('owner-id');
        $current = $this->kidIn(SigningKeyState::Current);
        $next = $this->kidIn(SigningKeyState::Next);

        $this->travelTo('2026-12-01 00:00:00');
        $scheduled = $this->scheduledRotation();
        $this->assertTrue($scheduled->isDue($this->app));
        $this->assertSame(0, Artisan::call($this->commandLine($scheduled)));
        $this->assertSame($current, $this->kidIn(SigningKeyState::Current));
        $this->assertSame($next, $this->kidIn(SigningKeyState::Next));
        $this->assertStringContainsString('Rotate at 2026-12-01T00:30:00+00:00 or later', Artisan::output());

        $this->travelTo('2026-12-01 00:30:00');
        $this->assertSame(0, Artisan::call($this->commandLine($scheduled)));
        $this->assertSame($next, $this->kidIn(SigningKeyState::Current));
    }

    /**
     * Two rotations at once, from two owners or a request sent again: the
     * one that commits first makes a new next key, which the other sees
     * once it has the keys' lock, so it doesn't promote that key too.
     */
    public function test_a_rotation_unless_too_soon_reads_the_next_key_under_its_lock(): void
    {
        $this->travelTo('2026-11-01 00:00:00');
        $keys = app(SigningKeys::class);
        $keys->rotate();
        $this->travelTo('2026-11-30 23:30:00');
        $other = true;
        Events::listen(TransactionBeginning::class, function () use ($keys, &$other) {
            if ($other) {
                $other = false;
                $keys->rotate('other-owner-id');
            }
        });

        try {
            $keys->rotateUnlessTooSoon('owner-id');
            $this->fail('Rotated a next key published moments before');
        } catch (RotationTooSoon $tooSoon) {
            $this->assertSame('2026-11-30T23:30:00+00:00', $tooSoon->nextPublishedAt->toIso8601String());
            $this->assertSame('2026-12-01T00:30:00+00:00', $tooSoon->rotatableAt->toIso8601String());
        }
    }

    public function test_a_revoked_key_leaves_the_jwks_at_once_and_the_next_one_takes_over(): void
    {
        Artisan::call('lanyard:keys:rotate');
        $current = $this->kidIn(SigningKeyState::Current);
        $next = $this->kidIn(SigningKeyState::Next);

        $this->assertSame(0, Artisan::call('lanyard:keys:revoke', ['kid' => $current]));

        $this->assertSame($next, $this->kidIn(SigningKeyState::Current));
        $this->assertNotContains($current, $this->publishedKids());
        $this->assertSame(1, Artisan::call('lanyard:keys:revoke', ['kid' => 'no-such-key']));
    }

    private function kidIn(SigningKeyState $state): string
    {
        return SigningKey::query()->where('state', $state)->sole()->kid;
    }

    private function scheduledRotation(): Event
    {
        return collect(app(Schedule::class)->events())->sole(fn (Event $event) => str_contains((string) $event->command, 'lanyard:keys:rotate'));
    }

    /** The command and options the scheduler runs, without PHP and artisan's paths. */
    private function commandLine(Event $event): string
    {
        return (string) preg_replace('/^.*\s(lanyard:.*)$/', '$1', (string) $event->command);
    }

    /** @return list<string> */
    private function publishedKids(): array
    {
        return array_column($this->getJson(route('lanyard.jwks'))->assertOk()->json('keys'), 'kid');
    }
}
