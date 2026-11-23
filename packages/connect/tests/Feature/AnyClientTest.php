<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Lanyard\Connect\SsoSessions;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\Fixtures\User;
use Lanyard\Connect\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * An app that signs people in with another OpenID client (Socialite, say)
 * and uses only the connector's session parts.
 */
class AnyClientTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('lanyard-connect.routes.sign_in', false);
        $app['config']->set('lanyard-connect.routes.sign_out', false);
    }

    protected function defineRoutes($router): void
    {
        parent::defineRoutes($router);

        // What the other client's callback does once it has validated the ID token.
        Route::middleware('web')->get('/socialite/callback', function (SsoSessions $sessions) {
            Auth::login(User::query()->create());
            $sessions->remember(session()->driver(), 'default', ['sub' => 'pairwise-sub-1', 'sid' => 'idp-session-1', 'auth_time' => time() - 400]);

            return 'Signed in';
        })->name('login');
    }

    #[Test]
    public function the_left_out_routes_are_not_registered(): void
    {
        $this->assertFalse(Route::has('logout'));
        $this->assertSame(url('/socialite/callback'), route('login'));
    }

    #[Test]
    public function back_channel_logout_live_sessions_and_step_up_work_for_a_session_it_remembered(): void
    {
        $idp = new FakeIdp;
        $this->get('/socialite/callback')->assertOk();
        $this->withCookie(config('session.cookie'), session()->getId());
        $user = auth()->user();

        $query = $this->authorizeQuery($this->get('/danger'));
        $this->answer($idp, $query, ['auth_time' => time()])->assertRedirect(url('/danger'));
        $this->get('/danger')->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->assertSame(0, DB::table('sso_identities')->count());

        $this->postLogoutToken($idp->logoutToken())->assertOk();

        $this->get('/private')->assertRedirect(route('login'));
        $this->assertSame(0, DB::table('sso_sessions')->count());
    }
}
