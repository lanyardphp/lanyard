<?php

namespace Lanyard\Tests;

use Illuminate\Config\Repository;
use Lanyard\Support\UserProviderNames;
use PHPUnit\Framework\TestCase;

final class UserProviderNamesTest extends TestCase
{
    public function test_a_guard_is_resolved_as_the_auth_manager_resolves_it(): void
    {
        $config = $this->config();

        $this->assertSame('staff', UserProviderNames::ofGuard($config, 'admin'));
        $this->assertSame('users', UserProviderNames::ofGuard($config, 'web'), 'A guard without a provider has the default one.');
        $this->assertSame('users', UserProviderNames::ofGuard($config, null), 'No guard is the default guard.');
    }

    private function config(): Repository
    {
        return new Repository(['auth' => [
            'defaults' => ['guard' => 'web', 'provider' => 'users'],
            'guards' => ['web' => ['driver' => 'session'], 'admin' => ['driver' => 'session', 'provider' => 'staff']],
            'providers' => [
                'users' => ['driver' => 'eloquent', 'model' => 'App\Models\User'],
                'people' => ['driver' => 'eloquent', 'model' => 'App\Models\User'],
                'staff' => ['driver' => 'eloquent', 'model' => 'App\Models\Staff'],
            ],
        ]]);
    }
}
