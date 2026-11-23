<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Foundation\Application;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Lanyard\Connect\Providers;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\Fixtures\User;
use Lanyard\Connect\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;

class LiveSessionsTest extends TestCase
{
    #[Test]
    public function a_session_whose_provider_session_was_logged_out_is_a_guest_on_its_next_request(): void
    {
        $idp = new FakeIdp;
        $this->signIn($idp);
        $this->get('/')->assertSee('Signed in as');

        $this->postLogoutToken($idp->logoutToken())->assertOk();

        $this->get('/private')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /**
     * The provider removed the person's access to this app, gave it back,
     * and they signed in again before the removal's logout token arrived:
     * the token ends the session from before the removal and leaves the
     * fresh one. Lanyard gives a fresh sign in a new sid; a provider whose
     * sid names its own session sends the same one, as here, and then the
     * token's iat alone tells the two apart.
     */
    #[Test]
    public function a_late_logout_token_for_removed_access_leaves_the_sign_in_after_access_came_back(): void
    {
        $this->freezeSecond();
        $idp = new FakeIdp;
        $this->signIn($idp);
        $before = session()->getId();
        $removedAt = now()->getTimestamp();
        $this->travel(app(Providers::class)->named()->leeway + 1)->seconds();
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->signIn($idp)->assertRedirect('/');
        $fresh = session()->getId();
        $this->assertEqualsCanonicalizing([$before, $fresh], DB::table('sso_sessions')->pluck('session_id')->all());

        $this->postLogoutToken($idp->logoutToken(['iat' => $removedAt, 'exp' => $removedAt + 120]))->assertOk();

        $this->assertSame([$fresh], DB::table('sso_sessions')->pluck('session_id')->all());
        $this->get('/private')->assertOk();
    }

    #[Test]
    public function without_a_sid_the_session_is_known_by_its_id(): void
    {
        $idp = new FakeIdp;
        $this->signIn($idp, ['sid' => null]);
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->get('/private')->assertOk();

        $this->postLogoutToken($idp->logoutToken(['sid' => null]))->assertOk();

        $this->get('/private')->assertRedirect(route('login'));
    }

    #[Test]
    public function a_session_signed_in_some_other_way_is_left_alone(): void
    {
        $this->actingAs(User::query()->create());

        $this->get('/private')->assertOk();
    }

    #[Test]
    #[DefineEnvironment('withoutLiveSessions')]
    public function the_check_can_be_left_out(): void
    {
        $this->signIn(new FakeIdp);
        DB::table('sso_sessions')->delete();

        $this->get('/private')->assertOk();
    }

    #[Test]
    #[DefineEnvironment('checkedInTheApiGroupToo')]
    public function the_check_runs_in_every_group_named_and_leaves_requests_without_a_session_alone(): void
    {
        $idp = new FakeIdp;
        $this->signIn($idp);
        $this->getJson('/api/me')->assertOk();

        $this->postLogoutToken($idp->logoutToken())->assertOk();

        $this->getJson('/api/me')->assertUnauthorized();
        $this->getJson('/api/status')->assertOk();
    }

    protected function defineRoutes($router): void
    {
        parent::defineRoutes($router);

        // An SPA's session-authenticated API (as Sanctum's stateful requests are), and one without a session.
        Route::middleware(['api', StartSession::class, 'auth:web'])->get('/api/me', fn () => 'Signed in as '.auth()->id());
        Route::middleware('api')->get('/api/status', fn () => 'Up');
    }

    protected function checkedInTheApiGroupToo(Application $app): void
    {
        $app['config']->set('lanyard-connect.live_sessions.groups', ['web', 'api']);
    }

    protected function withoutLiveSessions(Application $app): void
    {
        $app['config']->set('lanyard-connect.live_sessions.enabled', false);
    }
}
