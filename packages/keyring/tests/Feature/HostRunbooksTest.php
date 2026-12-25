<?php

namespace Lanyard\Keyring\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Keyring\Changes\AuthenticatorChanges;
use Keyring\Facades\Keyring;
use Keyring\Models\Authenticator;
use Lanyard\Keyring\Tests\Fixtures\User;
use Lanyard\Keyring\Tests\SignsIn;
use Lanyard\Keyring\Tests\TestCase;

/** What docs/host-operations.md's steps after a leak and for a restore count on, run as the page names them. */
final class HostRunbooksTest extends TestCase
{
    use SignsIn;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Down in this process alone: the file driver's storage/framework/down is Testbench's, which every parallel process reads.
        $app['config']->set(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    }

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

    public function test_while_down_with_a_secret_only_the_browser_that_opened_its_link_reaches_the_provider(): void
    {
        $app = $this->registerApp('restoring-app');
        $this->inABrowserOf(User::fixture('Lin'));
        // up takes out the storage/framework/maintenance.php that down writes, also when an assertion fails.
        $this->beforeApplicationDestroyed(function (): void {
            Artisan::call('up');
        });

        $this->assertSame(0, Artisan::call('down', ['--with-secret' => true]));
        $this->get($this->authorizeUrl($app))->assertServiceUnavailable();
        $this->redeem($app, 'a-code-from-before-the-dump')->assertServiceUnavailable();

        $link = '/'.$this->app->maintenanceMode()->data()['secret'];
        $bypass = $this->get($link)->assertRedirect('/')->getCookie('laravel_maintenance', decrypt: false);
        $this->withUnencryptedCookie('laravel_maintenance', (string) $bypass?->getValue());
        $this->redeem($app, $this->codeFor($app))->assertOk();
    }
}
