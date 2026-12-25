<?php

namespace Lanyard\Keyring\Tests\Feature;

use Keyring\Changes\AuthenticatorChanges;
use Keyring\Facades\Keyring;
use Keyring\Models\Authenticator;
use Lanyard\Keyring\Tests\Fixtures\User;
use Lanyard\Keyring\Tests\SignsIn;
use Lanyard\Keyring\Tests\TestCase;

/** What docs/host-operations.md's steps after a leak count on, run as the page names them. */
final class HostRunbooksTest extends TestCase
{
    use SignsIn;

    public function test_after_app_key_leaked_everyone_keeps_only_passkeys_and_security_keys_and_is_held_for_a_new_password(): void
    {
        $ada = User::withPasswordOnly('Ada');
        Authenticator::factory()->totp()->for($ada, 'authenticatable')->create();
        Authenticator::factory()->recoveryCodes()->for($ada, 'authenticatable')->create();
        $bo = User::fixture('Bo');
        Authenticator::factory()->recoveryCodes()->for($bo, 'authenticatable')->create();
        $cy = User::withPasswordOnly('Cy');

        $changes = app(AuthenticatorChanges::class);
        foreach ([$ada, $bo, $cy] as $person) {
            $changes->forceRemoveFactor($person, 'totp');
            $changes->forceRemoveFactor($person, 'recovery');
            Keyring::requirePasswordChange($person, 'The database leaked with APP_KEY.');
        }

        $factors = fn (User $person) => $person->authenticators()->pluck('factor')->all();
        $this->assertSame([[], ['security-key'], []], [$factors($ada), $factors($bo), $factors($cy)]);
        $this->assertSame([true, true, true], array_map(fn (User $person) => Keyring::requiresPasswordChange($person), [$ada, $bo, $cy]));
    }
}
