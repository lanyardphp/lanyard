<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Lanyard\Models\SigningKey;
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

    /** @return list<string> */
    private function publishedKids(): array
    {
        return array_column($this->getJson(route('lanyard.jwks'))->assertOk()->json('keys'), 'kid');
    }
}
