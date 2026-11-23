<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The demo's accounts have published passwords, TOTP secrets and recovery
 * codes (README.md), and its two apps fixed client IDs: none of that exists
 * outside developing and testing (DatabaseSeeder::ENVIRONMENTS), where anyone
 * who read the README could sign in with it.
 */
class DemoOnlyTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function elsewhere(): array
    {
        return ['production' => ['production'], 'staging' => ['staging']];
    }

    #[DataProvider('elsewhere')]
    public function test_the_demo_accounts_are_only_seeded_locally_and_under_test(string $environment)
    {
        $this->app['env'] = $environment;

        $this->assertThrows(
            fn () => $this->artisan('db:seed', ['--force' => true])->run(),
            RuntimeException::class,
            'only seeded with APP_ENV=local, testing, e2e.',
        );
        $this->assertSame(0, User::query()->count());
    }

    #[DataProvider('elsewhere')]
    public function test_the_welcome_page_only_shows_the_demo_accounts_locally_and_under_test(string $environment)
    {
        $this->app['env'] = $environment;

        $this->get(route('home'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('welcome')
            ->missing('demoAccounts'));
    }

    #[DataProvider('elsewhere')]
    public function test_putting_the_demo_accounts_back_is_refused_before_anything_is_deleted(string $environment)
    {
        $this->seed(DatabaseSeeder::class);
        $users = User::query()->pluck('id');
        $this->app['env'] = $environment;

        $this->artisan('example:reset')->assertFailed();

        $this->assertEquals($users, User::query()->pluck('id'));
    }

    public function test_seeding_registers_no_clients_and_the_oidc_config_knows_no_demo()
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('lanyard_clients', 0);
        $this->assertSame([], preg_grep('/demo/', array_keys(config('lanyard'))));
    }
}
