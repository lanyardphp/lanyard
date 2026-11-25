<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Support\Facades\Auth;
use Lanyard\Connect\ConnectServiceProvider;
use Lanyard\Connect\SsoDomainsEloquentUserProvider;
use Lanyard\LanyardServiceProvider;
use Lanyard\Laravel\LaravelServiceProvider;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;
use Lanyard\Subjects\Subjects;

/**
 * An IdP that also signs its people in through another provider
 * (lanyard/connect), whose user providers close the password path for SSO
 * domains: deleting someone still ends every session of theirs and forgets
 * their subjects, as both delete listeners only act for a record of the
 * guard's own Eloquent provider.
 */
final class ConnectInstalledTest extends TestCase
{
    use SignsIn;

    protected function getPackageProviders($app): array
    {
        return [LanyardServiceProvider::class, LaravelServiceProvider::class, ConnectServiceProvider::class];
    }

    public function test_deleting_someone_ends_their_sessions_and_forgets_their_subjects(): void
    {
        $this->assertInstanceOf(SsoDomainsEloquentUserProvider::class, Auth::guard('web')->getProvider(), 'The connector replaced the provider.');
        $this->assertInstanceOf(EloquentUserProvider::class, Auth::guard('web')->getProvider(), "The connector's user provider is still Laravel's Eloquent one.");
        $app = $this->registerApp('app');
        $deleted = User::fixture('Ada');
        $this->signIn($deleted);
        $signIn = $this->signInTo($app);
        $this->inBrowser('someone else')->signIn(User::fixture('Grace'));
        $someoneElse = $this->signInTo($app);
        $this->assertNotNull(app(Subjects::class)->existing($app, $deleted));

        $deleted->delete();

        $this->assertEnded([$signIn]);
        $this->assertLive([$someoneElse]);
        $this->assertDatabaseMissing('lanyard_subjects', ['user_id' => (string) $deleted->getKey()]);
    }
}
