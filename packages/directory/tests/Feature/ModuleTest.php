<?php

namespace Lanyard\Directory\Tests\Feature;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\URL;
use Lanyard\Directory\Tests\TestCase;
use Lanyard\Scopes;
use Orchestra\Testbench\Attributes\DefineEnvironment;

/** Installing the module: its scopes on Lanyard's list, and its paths under Lanyard's unless the host names others. */
final class ModuleTest extends TestCase
{
    public function test_its_scopes_are_on_lanyards_list_and_in_discovery(): void
    {
        $this->assertTrue(app(Scopes::class)->has('directory.read'));
        $this->assertTrue(app(Scopes::class)->has('directory.invite'));

        $supported = $this->getJson('/.well-known/openid-configuration')->assertOk()->json('scopes_supported');
        $this->assertContains('directory.read', $supported);
        $this->assertContains('directory.invite', $supported);
    }

    public function test_its_paths_are_under_lanyards_prefix_by_default(): void
    {
        $this->assertSame(URL::to('/oidc/directory/users'), route('lanyard.directory.users'));
        $this->assertSame(URL::to('/oidc/directory/invites'), route('lanyard.directory.invites'));
        $this->assertSame(URL::to('/oidc/invitations/continue'), route('lanyard.directory.invitation'));
    }

    #[DefineEnvironment('atTheHostsOwnPaths')]
    public function test_the_host_can_name_its_own_paths(): void
    {
        $this->assertSame(URL::to('/api/directory/users'), route('lanyard.directory.users'));
        $this->assertSame(URL::to('/api/directory/invites'), route('lanyard.directory.invites'));
        $this->assertSame(URL::to('/invitations/continue'), route('lanyard.directory.invitation'));
    }

    protected function atTheHostsOwnPaths(Application $app): void
    {
        $app['config']->set([
            'lanyard-directory.routes.api' => 'api/directory',
            'lanyard-directory.routes.invitation' => 'invitations/continue',
        ]);
    }
}
