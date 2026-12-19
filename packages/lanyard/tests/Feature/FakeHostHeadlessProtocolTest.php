<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Foundation\Application;
use Orchestra\Testbench\Attributes\DefineEnvironment;

/**
 * The protocol suite against the fake host with a frontend of its own
 * showing Lanyard's pages (lanyard.interactions.frontend): the same
 * behaviour, with each page read and answered through its handle.
 */
#[DefineEnvironment('withFrontend')]
final class FakeHostHeadlessProtocolTest extends FakeHostProtocolTest
{
    protected function withFrontend(Application $app): void
    {
        $app['config']->set('lanyard.interactions.frontend', '/interaction');
    }
}
