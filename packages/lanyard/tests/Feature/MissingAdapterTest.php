<?php

namespace Lanyard\Tests\Feature;

use Lanyard\Contracts\Assurance;
use Lanyard\Contracts\HostSessions;
use Lanyard\Exceptions\MissingAdapter;
use Lanyard\LanyardServiceProvider;
use Orchestra\Testbench\TestCase;

/** Lanyard installed without any adapter: the first use says what to install or configure. */
final class MissingAdapterTest extends TestCase
{
    public function test_a_host_without_a_session_adapter_is_told_how_to_get_one(): void
    {
        $this->expectException(MissingAdapter::class);
        $this->expectExceptionMessage('Lanyard has no session adapter. For a Keyring app: `composer require lanyard/keyring`. Otherwise set `lanyard.adapter.sessions` in config/lanyard.php to a class implementing `Lanyard\Contracts\HostSessions`.');

        app(HostSessions::class);
    }

    public function test_a_host_without_an_assurance_adapter_is_told_how_to_get_one(): void
    {
        $this->expectException(MissingAdapter::class);
        $this->expectExceptionMessage('set `lanyard.adapter.assurance` in config/lanyard.php to a class implementing `Lanyard\Contracts\Assurance`.');

        app(Assurance::class);
    }

    protected function getPackageProviders($app): array
    {
        return [LanyardServiceProvider::class];
    }
}
