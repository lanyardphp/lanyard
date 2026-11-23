<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * conformance/setup.sh, run for real. The in-memory database and the missing
 * CA bundle keep it away from the demo's clients and .env.
 */
class ConformanceSetupTest extends TestCase
{
    public function test_a_client_that_cant_be_registered_says_why()
    {
        $result = Process::path(base_path())
            ->env([
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => ':memory:',
                'CONFORMANCE_SERVER' => 'https://suite.test/#fragment',
                'CONFORMANCE_CA_BUNDLE' => false,
            ])
            ->run(['bash', 'conformance/setup.sh']);

        $this->assertTrue($result->failed());
        $this->assertStringContainsString('The redirect_uris.0 field format is invalid.', $result->output().$result->errorOutput());
    }
}
