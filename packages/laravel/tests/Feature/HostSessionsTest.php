<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Lanyard\Contracts\HostSessions;
use Lanyard\Laravel\Http\Middleware\TrackHostSession;
use Lanyard\Laravel\Tests\Fixtures\BreezeAuth;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;

/**
 * The host's sessions as the adapter keeps them: one per sign in, under a
 * handle only the browser's Laravel session holds, marked seen by requests
 * in the web group, and never claiming a password nobody saw.
 */
final class HostSessionsTest extends TestCase
{
    use SignsIn;

    /** Times are compared to the second: a request that crosses one mustn't fail the test. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    /**
     * A host's way to change the guard's user without a sign in, as an
     * impersonation package's quiet login does (no Login event), and its
     * confirm on a route outside the web group.
     *
     * @param  Router  $router
     */
    protected function defineWebRoutes($router): void
    {
        parent::defineWebRoutes($router);

        $router->post('/switch-to/{id}', function (string $id) {
            $guard = Auth::guard('web');
            $user = User::query()->findOrFail($id);
            session()->put($guard->getName(), $user->getAuthIdentifier());
            $guard->setUser($user);

            return 'switched';
        })->middleware('auth');
        $router->post('/confirm-password-outside-the-group', [BreezeAuth::class, 'confirmPassword'])->middleware('auth')->withoutMiddleware(TrackHostSession::class);
    }

    public function test_signing_in_starts_a_session_with_the_password_proved_then(): void
    {
        $user = User::fixture();
        $now = now()->getTimestamp();

        $this->signIn($user);

        $hostSession = $this->hostSession();
        $this->assertSame((string) $user->getKey(), $hostSession->user_id);
        $this->assertEquals([$now, $now, $now, null], [$hostSession->signed_in_at, $hostSession->password_verified_at, $hostSession->last_seen_at, $hostSession->ended_at]);
        $this->assertSame(40, strlen($this->handle()));
    }

    public function test_a_route_in_the_web_group_marks_the_session_seen_at_most_once_a_minute(): void
    {
        $this->signIn(User::fixture());
        $signedInAt = now()->getTimestamp();

        $this->travel(59)->seconds();
        $this->get('/')->assertOk();
        $this->assertEquals($signedInAt, $this->hostSession()->last_seen_at);

        $this->travel(1)->seconds();
        $this->get('/')->assertOk();
        $this->assertEquals($signedInAt + 60, $this->hostSession()->last_seen_at);
    }

    public function test_a_password_confirmed_since_the_last_request_is_proved_on_the_clock_not_the_value_the_host_wrote(): void
    {
        $this->signIn(User::fixture());
        $this->travel(10)->minutes();

        $this->post('/confirm-password', ['password' => 'password'])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk();

        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at);
    }

    /** However long the browser takes to come back through the web group: a confirm sent as JSON, say, then only API calls. */
    public function test_a_password_confirmed_is_proved_when_it_was_confirmed_not_when_the_browser_next_comes_back(): void
    {
        $app = $this->registerApp('app');
        $this->signIn(User::fixture());
        $this->travel(10)->minutes();
        $this->post('/confirm-password', ['password' => 'password'])->assertRedirect('/dashboard');
        $confirmedAt = now()->getTimestamp();

        $this->travel(100)->minutes();

        $this->get($this->authorizeUrl($app).'&max_age=60')->assertRedirect(route('password.confirm'));
        $this->assertEquals($confirmedAt, $this->hostSession()->password_verified_at);
    }

    /** With the cookie driver the browser holds its Laravel session, so it can send an old copy again. */
    public function test_the_session_a_confirmation_left_brings_no_new_confirmation_when_sent_again(): void
    {
        $app = $this->registerApp('app');
        $this->signIn(User::fixture());
        $this->travel(10)->minutes();
        $this->post('/confirm-password', ['password' => 'password'])->assertRedirect('/dashboard');
        $confirmedAt = now()->getTimestamp();
        $leftByTheConfirmation = session()->all();
        $this->get('/dashboard')->assertOk();
        $this->travel(30)->minutes();

        session()->flush();
        session()->put($leftByTheConfirmation);
        $this->app['auth']->forgetGuards();

        $this->get($this->authorizeUrl($app).'&prompt=login')->assertRedirect(route('password.confirm'));
        $this->assertEquals($confirmedAt, $this->hostSession()->password_verified_at);
    }

    public function test_a_password_confirmed_before_the_sign_in_is_not_counted_after_it(): void
    {
        $user = User::fixture();
        $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->signIn($user);
        $signedInAt = now()->getTimestamp();
        $this->travel(2)->minutes();

        $this->get('/dashboard')->assertOk();

        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
    }

    public function test_a_remember_me_resume_starts_a_new_idp_session_that_claims_no_password(): void
    {
        $app = $this->registerApp('app');
        $remembered = $this->signIn(User::fixture(), remember: true)->getCookie($recaller = $this->app['auth']->guard('web')->getRecallerName());
        $before = $this->signInTo($app);
        $this->assertNotNull($remembered);

        // The Laravel session ran out; the "remember me" cookie didn't.
        $this->inBrowser('the same one, later');
        $this->withCookie($recaller, (string) $remembered->getValue())->get('/dashboard')->assertOk();

        $this->assertNull($this->hostSession()->password_verified_at);
        $this->post('/confirm-password', ['password' => 'password']);
        $this->assertNotSame($before['sid'], $this->signInTo($app)['sid']);
    }

    public function test_a_browser_signed_in_before_the_adapter_was_installed_gets_a_session_that_claims_no_password(): void
    {
        $user = User::fixture();
        $this->actingAs($user);

        $this->get('/dashboard')->assertOk();

        $this->assertNull($this->hostSession()->password_verified_at);
        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->signed_in_at);
        $this->assertSame((string) $user->getKey(), $this->hostSession()->user_id);
    }

    public function test_a_handle_whose_session_is_someone_elses_is_no_session(): void
    {
        $this->signIn(User::fixture('Ada'));
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session']->driver());
        $this->assertNotNull(app(HostSessions::class)->current($request));

        $this->app['auth']->guard('web')->setUser(User::fixture('Mallory'));

        $this->assertNull(app(HostSessions::class)->current($request));
        $this->get('/dashboard')->assertOk();
        $this->assertNull($this->hostSession()->ended_at);
    }

    public function test_a_password_confirmed_while_the_session_is_someone_elses_never_counts_for_its_owner(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $mallory = User::fixture('Mallory');
        $remembered = $this->signIn($ada, remember: true)->getCookie($recaller = $this->app['auth']->guard('web')->getRecallerName());
        $this->assertNotNull($remembered);
        $this->inBrowser('the same one, later');
        $this->withCookie($recaller, (string) $remembered->getValue())->get('/dashboard')->assertOk();
        $this->travel(5)->minutes();

        $this->switchTo($mallory);
        $this->post('/confirm-password', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->get('/dashboard')->assertOk();
        $this->switchTo($ada);

        $this->get($this->authorizeUrl($app))->assertRedirect(route('password.confirm'));
        $this->assertNull($this->hostSession()->password_verified_at);
    }

    public function test_a_password_confirmed_while_the_session_is_someone_elses_doesnt_meet_prompt_login(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $this->signIn($ada);
        $signedInAt = now()->getTimestamp();
        $this->travel(30)->minutes();

        $this->switchTo(User::fixture('Mallory'));
        $this->post('/confirm-password', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->switchTo($ada);

        $this->get($this->authorizeUrl($app).'&prompt=login')->assertRedirect(route('password.confirm'));
        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
    }

    /** Confirmed where the middleware doesn't look, then switched back in a request it does: seen before the switch, so counted for nobody. */
    public function test_a_password_confirmed_outside_the_group_while_the_session_is_someone_elses_never_counts_for_its_owner(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $this->signIn($ada);
        $signedInAt = now()->getTimestamp();
        $this->travel(30)->minutes();

        $this->switchTo(User::fixture('Mallory'));
        $this->post('/confirm-password-outside-the-group', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->switchTo($ada);

        $this->get($this->authorizeUrl($app).'&max_age=60')->assertRedirect(route('password.confirm'));
        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
    }

    public function test_a_new_sign_in_in_the_same_browser_ends_the_session_it_had(): void
    {
        $app = $this->registerApp('app');
        $this->signIn(User::fixture('Ada'));
        $replaced = $this->signInTo($app);

        $this->app['auth']->guard('web')->login(User::fixture('Grace'));

        $this->assertEnded([$replaced]);
    }

    public function test_a_session_that_ended_never_comes_back(): void
    {
        $app = $this->registerApp('app');
        $user = User::fixture();
        $this->signIn($user);
        $this->inBrowser('second')->signIn($user);
        $this->signInTo($app);
        $ended = session()->all();
        $this->inBrowser('first')->post('/logout-other-devices', ['password' => 'password']);

        // The second browser's session written back as it was: a request in flight, a copied cookie.
        $this->inBrowser('second');
        session()->put($ended);
        $this->app['auth']->forgetGuards();

        $this->get($this->authorizeUrl($app))->assertRedirect('/login');
        $this->assertGuest();
        $this->assertNull(session('lanyard_laravel.handle'));
    }

    private function switchTo(User $user): void
    {
        $this->post('/switch-to/'.$user->getKey())->assertOk();
        $this->app['auth']->forgetGuards();
    }
}
