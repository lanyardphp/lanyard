<?php

namespace Lanyard\Keyring\Tests\Feature;

use Illuminate\Support\Facades\Event;
use Keyring\Facades\Keyring;
use Lanyard\Events\SignalReceived;
use Lanyard\Keyring\Tests\Fixtures\User;
use Lanyard\Keyring\Tests\TestCase;
use Lanyard\Signals\Effects;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A sender reported someone's credential compromised (handoff 4, assumed
 * choice 33): besides Lanyard signing them out everywhere, Keyring holds
 * them until they choose a new password. Nothing else places a hold.
 */
final class CompromisedPasswordTest extends TestCase
{
    public function test_a_reported_credential_compromise_holds_the_person_until_they_choose_a_new_password(): void
    {
        $user = User::fixture();
        $someoneElse = User::fixture('Grace');

        Event::dispatch(new SignalReceived('https://vendor.example', null, Effects::CREDENTIAL_COMPROMISE, 'jti-1', (string) $user->getKey()));

        $this->assertTrue(Keyring::requiresPasswordChange($user));
        $this->assertFalse(Keyring::requiresPasswordChange($someoneElse));
    }

    #[DataProvider('noHold')]
    public function test_no_other_signal_holds_anyone(string $type, bool $named): void
    {
        $user = User::fixture();

        Event::dispatch(new SignalReceived('https://vendor.example', null, $type, 'jti-1', $named ? (string) $user->getKey() : null));

        $this->assertFalse(Keyring::requiresPasswordChange($user));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function noHold(): iterable
    {
        yield 'a disabled account' => [Effects::ACCOUNT_DISABLED, true];
        yield 'a revoked session' => [Effects::SESSION_REVOKED, true];
        yield 'a compromise naming nobody known' => [Effects::CREDENTIAL_COMPROMISE, false];
    }
}
