<?php

namespace Lanyard\Laravel\Tests\Feature;

use Lanyard\Contracts\HostSessions;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;

/**
 * HostSessions::signOutEverywhere() on Laravel's own auth (handoff 4,
 * choice 32): every host session of the person's ends, so each browser is
 * signed out on its next request, as logging out other devices does; their
 * IdP sessions end at once; and their "remember me" token is cycled, so no
 * copy of the cookie signs back in (A-3).
 */
final class SignOutEverywhereTest extends TestCase
{
    use SignsIn;

    public function test_it_ends_every_session_of_the_persons_and_signs_each_browser_out_on_its_next_request(): void
    {
        $user = User::fixture('Ada');
        $app = $this->registerApp('app');

        $this->signIn($user);
        $first = $this->signInTo($app);
        $this->inBrowser('second')->signIn($user);
        $second = $this->signInTo($app);
        $this->inBrowser('someone else')->signIn(User::fixture('Grace'));
        $someoneElse = $this->signInTo($app);

        $this->app->make(HostSessions::class)->signOutEverywhere((string) $user->getAuthIdentifier());

        $this->assertEnded([$first, $second]);
        $this->assertLive([$someoneElse]);
        $this->assertSame(1, $this->app['db']->table('lanyard_host_sessions')->whereNull('ended_at')->count());

        $this->inBrowser('first')->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
        $this->inBrowser('second')->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
        $this->inBrowser('someone else')->get('/dashboard')->assertOk();
    }

    public function test_a_remember_me_cookie_doesnt_sign_back_in(): void
    {
        $user = User::fixture();
        $remembered = $this->signIn($user, remember: true)->getCookie($recaller = $this->app['auth']->guard('web')->getRecallerName());
        $this->assertNotNull($remembered);

        $this->app->make(HostSessions::class)->signOutEverywhere((string) $user->getAuthIdentifier());

        // The Laravel session ran out; the "remember me" cookie didn't.
        $this->inBrowser('later');
        $this->withCookie($recaller, (string) $remembered->getValue())->get('/dashboard')->assertRedirect('/login');

        $this->assertGuest();
        $this->assertSame(0, $this->app['db']->table('lanyard_host_sessions')->whereNull('ended_at')->count());
    }

    public function test_a_person_the_host_doesnt_know_changes_nothing(): void
    {
        $this->signIn(User::fixture());

        $this->app->make(HostSessions::class)->signOutEverywhere('404');

        $this->assertSame(1, $this->app['db']->table('lanyard_host_sessions')->whereNull('ended_at')->count());
        $this->get('/dashboard')->assertOk();
    }
}
