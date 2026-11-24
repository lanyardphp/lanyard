<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Routing\AbstractRouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\Fixtures\User;
use Lanyard\Connect\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * An app with its own login (email and password, named login) and a "Sign
 * in with SSO" button beside it, set up as the README's "Beside the app's
 * own login" says.
 */
class LocalLoginBesideSsoTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('lanyard-connect.routes.sign_in', 'sso/login');
        $app['config']->set('lanyard-connect.routes.sign_out', 'sso/logout');
        $app['config']->set('lanyard-connect.routes.names', ['sign_in' => 'oidc.login', 'sign_out' => 'oidc.logout']);
    }

    protected function defineRoutes($router): void
    {
        parent::defineRoutes($router);

        Route::middleware(['web', 'guest'])->get('/login', fn () => 'Email and password, or Sign in with SSO')->name('login');
        $this->definePasswordLogin();
    }

    #[Test]
    public function the_apps_login_page_and_the_sso_button_are_routes_of_their_own(): void
    {
        new FakeIdp;

        $this->get('/login')->assertOk()->assertSee('Sign in with SSO');
        $this->get('/private')->assertRedirect(url('/login'));
        $this->authorizeQuery($this->get(route('oidc.login')));
        $this->assertSame(url('/sso/login'), route('oidc.login'));
        // What php artisan route:cache does, which throws on two routes of one name.
        $this->assertInstanceOf(AbstractRouteCollection::class, $routes = Route::getRoutes());
        $this->assertArrayHasKey('oidc.logout', $routes->toSymfonyRouteCollection()->all());
    }

    #[Test]
    public function a_local_login_and_an_sso_login_sign_in_on_one_app(): void
    {
        $idp = new FakeIdp;
        $idp->metadata['end_session_endpoint'] = 'https://idp.example/logout';
        $bob = User::query()->create(['email' => 'bob@example.com', 'password' => Hash::make('bobs-password')]);

        $this->post('/login', ['email' => 'bob@example.com', 'password' => 'bobs-password'])->assertRedirect(url('/'));
        $this->assertAuthenticatedAs($bob);
        $this->assertSame(0, DB::table('sso_sessions')->count());

        $this->post(route('oidc.logout'))->assertRedirect(url('/'));
        $this->assertGuest();

        $this->answer($idp, $this->authorizeQuery($this->get('/sso/login')))->assertRedirect(url('/'));
        $this->assertAuthenticatedAs($shadow = User::query()->whereKeyNot($bob->id)->sole());
        $this->assertSame((string) $shadow->id, DB::table('sso_identities')->sole()->user_id);
        $this->assertSame(1, DB::table('sso_sessions')->count());

        $this->assertStringStartsWith('https://idp.example/logout?', (string) $this->post(route('oidc.logout'))->headers->get('Location'));
        $this->assertGuest();
    }
}
