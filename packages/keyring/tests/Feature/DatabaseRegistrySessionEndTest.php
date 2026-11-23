<?php

namespace Lanyard\Keyring\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Keyring\Contracts\SessionRegistry;
use RuntimeException;

/** Every way a session ends, on Keyring's database session registry, which keyring:sweep sweeps. */
final class DatabaseRegistrySessionEndTest extends SessionEndTestCase
{
    protected function driver(): string
    {
        return 'database';
    }

    public function test_keyrings_sweep_ends_a_session_that_idled_out(): void
    {
        config(['keyring.sessions.idle' => '10m']);
        $this->travel(11)->minutes();

        $this->assertSame(0, Artisan::call('keyring:sweep'));

        $this->assertEnded('laptop', 'phone', 'grace');
    }

    public function test_keyrings_sweep_ends_a_session_that_expired(): void
    {
        app(SessionRegistry::class)->update($this->browserSession('phone')->id, ['expiresAt' => now()->getTimestamp()]);

        $this->assertSame(0, Artisan::call('keyring:sweep'));

        $this->assertEnded('phone');
    }

    /** At least once: an ending Lanyard failed to take isn't noted as announced, so keyring:sweep announces it again. */
    public function test_keyrings_sweep_announces_again_an_ending_lanyard_failed_to_take(): void
    {
        Exceptions::fake();
        $this->failingOnce('sessions');

        $this->inBrowser('laptop')->post(route('logout'))->assertRedirect();
        Exceptions::assertReported(RuntimeException::class);
        $this->assertEnded();

        $this->travel(6)->minutes();
        $this->assertSame(0, Artisan::call('keyring:sweep'));

        $this->assertEnded('laptop');
    }
}
