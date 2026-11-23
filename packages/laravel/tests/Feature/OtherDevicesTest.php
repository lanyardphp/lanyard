<?php

namespace Lanyard\Laravel\Tests\Feature;

use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;

/**
 * "Log out other devices" (Auth::logoutOtherDevices()) ends every other
 * IdP session of that person's at once, keeps this browser's, and signs
 * each other browser out of the host on its next request, though the host
 * doesn't use Laravel's auth.session (Robert's answer 4).
 */
final class OtherDevicesTest extends TestCase
{
    use SignsIn;

    public function test_it_ends_the_persons_other_sessions_keeps_this_one_and_signs_the_others_out_on_their_next_request(): void
    {
        $user = User::fixture('Ada');
        $app = $this->registerApp('app');

        $this->signIn($user);
        $here = $this->signInTo($app);
        $this->inBrowser('second')->signIn($user);
        $second = $this->signInTo($app);
        $this->inBrowser('third')->signIn($user);
        $third = $this->signInTo($app);
        $this->inBrowser('someone else')->signIn(User::fixture('Grace'));
        $someoneElse = $this->signInTo($app);
        $this->inBrowser('first');

        $this->post('/logout-other-devices', ['password' => 'password'])->assertRedirect('/dashboard');

        $this->assertEnded([$second, $third]);
        $this->assertLive([$here, $someoneElse]);
        $this->get('/dashboard')->assertOk();

        $this->inBrowser('second')->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
        $this->inBrowser('third')->get('/')->assertOk();
        $this->assertGuest();
        $this->inBrowser('someone else')->get('/dashboard')->assertOk();
    }

    /** Laravel 13.31 and later turn its "remember me" cookie away too: it carries the password hash logging out other devices replaced. */
    public function test_a_browser_whose_session_ended_doesnt_come_back_with_its_remember_me_cookie(): void
    {
        $user = User::fixture();
        $this->signIn($user);
        $remembered = $this->inBrowser('second')->signIn($user, remember: true)->getCookie($recaller = $this->app['auth']->guard('web')->getRecallerName());
        $this->assertNotNull($remembered);
        $this->inBrowser('first')->post('/logout-other-devices', ['password' => 'password']);

        // The second browser's Laravel session ran out; its "remember me" cookie didn't.
        $this->inBrowser('second, later');
        $this->withCookie($recaller, (string) $remembered->getValue())->get('/dashboard')->assertRedirect('/login');

        $this->assertGuest();
        $this->assertSame(1, $this->app['db']->table('lanyard_host_sessions')->whereNull('ended_at')->count(), 'Only the first browser\'s session is live.');
    }

    public function test_signing_out_a_browser_whose_session_ended_ends_nothing_again(): void
    {
        $user = User::fixture();
        $app = $this->registerApp('app');

        $this->signIn($user);
        $this->inBrowser('second')->signIn($user);
        $second = $this->signInTo($app);
        $hash = $this->hostSession()->handle_hash;
        $this->inBrowser('first');
        $this->post('/logout-other-devices', ['password' => 'password']);
        $endedAt = $this->app['db']->table('lanyard_host_sessions')->where('handle_hash', $hash)->value('ended_at');
        $this->travel(5)->minutes();

        $this->inBrowser('second')->get('/dashboard')->assertRedirect('/login');

        $this->assertEnded([$second]);
        $this->assertSame($endedAt, $this->app['db']->table('lanyard_host_sessions')->where('handle_hash', $hash)->value('ended_at'));
    }
}
