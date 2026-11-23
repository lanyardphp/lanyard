<?php

namespace Lanyard\Directory\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Directory\Tests\TestCase;
use Lanyard\LanyardServiceProvider;
use Lanyard\Scopes;
use Lanyard\Testing\FakeHostServiceProvider;

/** Lanyard without the directory: no directory scopes, so no client can be registered for them, and no routes. */
final class WithoutTheModuleTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [LanyardServiceProvider::class, FakeHostServiceProvider::class];
    }

    public function test_there_are_no_directory_scopes_or_routes(): void
    {
        $this->assertFalse(app(Scopes::class)->has('directory.read'));
        $this->assertFalse(app(Scopes::class)->has('directory.invite'));
        $this->assertFalse(Route::has('lanyard.directory.users'));
        $this->assertFalse(Route::has('lanyard.directory.invitation'));
    }

    public function test_no_client_can_be_registered_for_a_directory_scope(): void
    {
        $this->expectException(ValidationException::class);

        app(ClientRegistrations::class)->make(name: 'shop', redirectUris: ['https://shop.example/callback'], scopes: ['openid', 'directory.read']);
    }
}
