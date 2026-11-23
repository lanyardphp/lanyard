<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Lanyard\Contracts\HostSessions;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;

/**
 * A session is alive while the Laravel session is: seen within
 * session.lifetime and the minute between two marks, its person still
 * there. The sweep ends the IdP sessions on one that isn't, which nothing
 * else said had ended, and leaves a live one alone.
 */
final class SweepTest extends TestCase
{
    use SignsIn;

    /** Times are compared to the second: a request that crosses one mustn't fail the test. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    public function test_the_sweep_ends_a_session_idle_past_the_session_lifetime_and_leaves_a_live_one_alone(): void
    {
        config(['session.lifetime' => 30]);
        $app = $this->registerApp('app');

        $this->signIn(User::fixture('Ada'));
        $idle = $this->signInTo($app);
        $this->inBrowser('busy')->signIn(User::fixture('Grace'));
        $busy = $this->signInTo($app);

        $this->travel(20)->minutes();
        $this->get('/dashboard')->assertOk();
        $this->travel(12)->minutes();

        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertEnded([$idle]);
        $this->assertLive([$busy]);
    }

    public function test_the_sweep_ends_a_session_whose_person_is_gone(): void
    {
        $app = $this->registerApp('app');
        $gone = User::fixture('Ada');

        $this->signIn($gone);
        $signIn = $this->signInTo($app);
        $this->inBrowser('still here')->signIn(User::fixture('Grace'));
        $stillHere = $this->signInTo($app);

        // Gone without an Eloquent event: removed in the database, say.
        $this->app['db']->table('users')->where('id', $gone->getKey())->delete();
        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertEnded([$signIn]);
        $this->assertLive([$stillHere]);
    }

    public function test_a_session_is_live_until_it_has_been_unseen_for_the_session_lifetime_and_a_minute(): void
    {
        $this->signIn(User::fixture());
        $lifetime = config('session.lifetime') * 60;
        $seenAt = now()->getTimestamp();

        $this->assertTrue(app(HostSessions::class)->isLive($this->handle(), $seenAt + $lifetime + 60));
        $this->assertFalse(app(HostSessions::class)->isLive($this->handle(), $seenAt + $lifetime + 61));
    }
}
