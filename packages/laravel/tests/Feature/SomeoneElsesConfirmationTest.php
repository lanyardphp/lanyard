<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Auth\AuthManager;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Lanyard\Laravel\Http\Middleware\TrackHostSession;
use Lanyard\Laravel\Tests\Fixtures\BreezeAuth;
use Lanyard\Laravel\Tests\Fixtures\FindGuardUsersEarly;
use Lanyard\Laravel\Tests\Fixtures\ImpersonateForTheRequest;
use Lanyard\Laravel\Tests\Fixtures\Staff;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * auth.password_confirmed_at is one value for the whole Laravel session and
 * says nothing of whose password was checked: one confirmed while someone
 * other than the session's owner was on a guard (an impersonation, a quiet
 * login, a user of another guard) never counts as the owner's password.
 */
final class SomeoneElsesConfirmationTest extends TestCase
{
    use SignsIn;

    /** Times are compared to the second: a request that crosses one mustn't fail the test. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    /**
     * A guard for staff, on a provider of its own, and one for admins on the
     * users' provider. Then three that name no provider: a session guard
     * (the default provider's, the users'), one of the host's own driver
     * (Auth::extend()) that makes a session guard, so the default provider's
     * too, and one of the host's own that isn't a session guard (a token
     * guard, Auth::viaRequest()) and happens to find the users too, which
     * nothing says it does. Last, one of the host's own that names no
     * provider but builds its session guard on the staff table's.
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.providers.staff', ['driver' => 'eloquent', 'model' => User::class]);
        $app['config']->set('auth.guards.staff', ['driver' => 'session', 'provider' => 'staff']);
        $app['config']->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('auth.defaults.provider', 'users');
        $app['config']->set('auth.guards.plain', ['driver' => 'session']);
        $app['config']->set('auth.guards.custom', ['driver' => 'host-own']);
        $app['config']->set('auth.guards.token', ['driver' => 'host-token']);
        $app['config']->set('auth.providers.staff-table', ['driver' => 'eloquent', 'model' => Staff::class]);
        $app['config']->set('auth.guards.staffown', ['driver' => 'staff-own']);
        $app->afterResolving('auth', function (AuthManager $auth) {
            $auth->extend('host-own', fn ($app, string $name, array $config) => $auth->createSessionDriver($name, $config));
            $auth->extend('staff-own', fn ($app, string $name, array $config) => $auth->createSessionDriver($name, [...$config, 'provider' => 'staff-table']));
            $auth->viaRequest('host-token', fn (Request $request) => User::query()->find($request->header('X-User')));
        });
    }

    /** @param  Application  $app */
    protected function onADatabaseProvider($app): void
    {
        $app['config']->set('auth.providers.users', ['driver' => 'database', 'table' => 'users']);
    }

    /**
     * lanyard.guard (web) itself of the host's own driver, a session guard that names no provider.
     *
     * @param  Application  $app
     */
    protected function withTheGuardOfTheHostsOwnDriver($app): void
    {
        $app['config']->set('auth.guards.web', ['driver' => 'host-own']);
    }

    /**
     * A host's ways to change the guard's user: quietly, as an impersonation
     * package does (no Login event), with a Login, or for one request; its
     * confirm on a route outside the web group; a confirm for each of the
     * other guards; and a middleware of its own right after StartSession,
     * ahead of TrackHostSession, that finds other guards' users early.
     *
     * @param  Router  $router
     */
    protected function defineWebRoutes($router): void
    {
        parent::defineWebRoutes($router);

        $group = $router->getMiddlewareGroups()['web'];
        $afterStartSession = (int) array_search(StartSession::class, $group, true) + 1;
        array_splice($group, $afterStartSession, 0, [FindGuardUsersEarly::class]);
        $router->middlewareGroup('web', $group);

        $router->post('/switch-to/{id}', function (string $id) {
            $guard = Auth::guard('web');
            $user = User::query()->findOrFail($id);
            session()->put($guard->getName(), $user->getAuthIdentifier());
            $guard->setUser($user);

            return 'switched';
        })->middleware('auth');
        $router->post('/switch-outside-the-group-to/{id}', function (string $id) {
            $guard = Auth::guard('web');
            $user = User::query()->findOrFail($id);
            session()->put($guard->getName(), $user->getAuthIdentifier());
            $guard->setUser($user);

            return 'switched';
        })->middleware('auth')->withoutMiddleware(TrackHostSession::class);
        $router->post('/log-in-as/{id}', function (string $id) {
            Auth::guard('web')->login(User::query()->findOrFail($id));

            return 'logged in';
        })->middleware('auth');
        $router->post('/confirm-password-outside-the-group', [BreezeAuth::class, 'confirmPassword'])->middleware('auth')->withoutMiddleware(TrackHostSession::class);
        $router->post('/as/confirm-password', [BreezeAuth::class, 'confirmPassword'])->middleware(['auth', ImpersonateForTheRequest::class]);
        $router->get('/as/dashboard', fn () => 'dashboard')->middleware(['auth', ImpersonateForTheRequest::class]);

        foreach (['staff', 'admin', 'plain', 'custom'] as $guard) {
            $router->post("/{$guard}/login/{id}", function (string $id) use ($guard) {
                Auth::guard($guard)->login(User::query()->findOrFail($id));

                return 'signed in';
            });
            $router->post("/{$guard}/confirm-password", function (Request $request) use ($guard) {
                if (! Auth::guard($guard)->validate(['email' => data_get($request->user(), 'email'), 'password' => $request->input('password')])) {
                    throw ValidationException::withMessages(['password' => 'The provided password is incorrect.']);
                }

                $request->session()->put('auth.password_confirmed_at', time());

                return 'confirmed';
            })->middleware("auth:{$guard}");
        }

        $router->post('/staffown/login/{id}', function (string $id) {
            Auth::guard('staffown')->login(Staff::query()->findOrFail($id));

            return 'signed in';
        });
        $router->post('/staffown/confirm-password', function (Request $request) {
            if (! Auth::guard('staffown')->validate(['email' => $request->input('email'), 'password' => $request->input('password')])) {
                throw ValidationException::withMessages(['password' => 'The provided password is incorrect.']);
            }

            $request->session()->put('auth.password_confirmed_at', time());

            return 'confirmed';
        })->middleware('auth:staffown');

        // A token guard of the host's own that says whom it found (Authenticated), as a session guard does.
        $router->post('/token/confirm-password', function (Request $request) {
            $user = Auth::guard('token')->user() ?? abort(401);
            event(new Authenticated('token', $user));

            if (! Hash::check((string) $request->input('password'), (string) $user->getAuthPassword())) {
                throw ValidationException::withMessages(['password' => 'The provided password is incorrect.']);
            }

            $request->session()->put('auth.password_confirmed_at', time());

            return 'confirmed';
        });
    }

    public function test_a_remember_me_session_gets_no_password_from_someone_elses_confirmation(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $remembered = $this->signIn($ada, remember: true)->getCookie($recaller = $this->app['auth']->guard('web')->getRecallerName());
        $this->assertNotNull($remembered);
        $this->inBrowser('the same one, later');
        $this->withCookie($recaller, (string) $remembered->getValue())->get('/dashboard')->assertOk();
        $this->travel(5)->minutes();

        $this->switchTo(User::fixture('Mallory'));
        $this->post('/confirm-password', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->get('/dashboard')->assertOk();
        $this->switchTo($ada);

        $this->get($this->authorizeUrl($app))->assertRedirect(route('password.confirm'));
        $this->assertNull($this->hostSession()->password_verified_at);
    }

    public function test_someone_elses_confirmation_doesnt_meet_prompt_login(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $signedInAt = $this->signInHalfAnHourAgo($ada);

        $this->switchTo(User::fixture('Mallory'));
        $this->post('/confirm-password', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->switchTo($ada);

        $this->get($this->authorizeUrl($app).'&prompt=login')->assertRedirect(route('password.confirm'));
        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
    }

    /** Its owner is found from the row, for a session the adapter started before it kept the owner beside the handle. */
    public function test_someone_elses_confirmation_doesnt_count_in_a_session_started_before_its_owner_was_kept(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $signedInAt = $this->signInHalfAnHourAgo($ada);
        session()->forget('lanyard_laravel.user_id');

        $this->switchTo(User::fixture('Mallory'));
        $this->post('/confirm-password', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->switchTo($ada);

        $this->get($this->authorizeUrl($app).'&prompt=login')->assertRedirect(route('password.confirm'));
        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
    }

    /** The guard's user is the owner again once the request is done, as a per-request impersonation leaves it. */
    public function test_someone_elses_confirmation_doesnt_count_when_the_owner_is_put_back_in_the_same_request(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $mallory = User::fixture('Mallory');
        $mallory->update(['password' => 'mallorys-own']);
        $signedInAt = $this->signInHalfAnHourAgo($ada);
        $this->post('/confirm-password', ['password' => 'mallorys-own'])->assertSessionHasErrors('password');

        $this->post('/as/confirm-password?as='.$mallory->getKey(), ['password' => 'mallorys-own'])->assertSessionHasNoErrors();
        $this->app['auth']->forgetGuards();

        $this->get($this->authorizeUrl($app).'&prompt=login')->assertRedirect(route('password.confirm'));
        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
    }

    public function test_someone_elses_confirmation_in_the_group_doesnt_count_after_a_switch_back_outside_it(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $signedInAt = $this->signInHalfAnHourAgo($ada);

        $this->switchTo(User::fixture('Mallory'));
        $this->post('/confirm-password', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->switchTo($ada, outsideTheGroup: true);

        $this->get($this->authorizeUrl($app).'&max_age=60')->assertRedirect(route('password.confirm'));
        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
    }

    public function test_someone_elses_confirmation_outside_the_group_doesnt_count_after_a_switch_back_in_it(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $signedInAt = $this->signInHalfAnHourAgo($ada);

        $this->switchTo(User::fixture('Mallory'));
        $this->post('/confirm-password-outside-the-group', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->switchTo($ada);

        $this->get($this->authorizeUrl($app).'&max_age=60')->assertRedirect(route('password.confirm'));
        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
    }

    public function test_someone_elses_confirmation_and_the_switch_back_both_outside_the_group_dont_count(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $signedInAt = $this->signInHalfAnHourAgo($ada);

        $this->switchTo(User::fixture('Mallory'), outsideTheGroup: true);
        $this->post('/confirm-password-outside-the-group', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->switchTo($ada, outsideTheGroup: true);

        $this->get($this->authorizeUrl($app).'&max_age=60')->assertRedirect(route('password.confirm'));
        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
    }

    public function test_a_confirmation_on_another_guard_for_its_own_user_doesnt_count(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $signedInAt = $this->signInHalfAnHourAgo($ada);
        $this->post('/staff/login/'.User::fixture('Grace')->getKey())->assertOk();
        $this->app['auth']->forgetGuards();

        $this->post('/staff/confirm-password', ['password' => 'password'])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->get($this->authorizeUrl($app).'&prompt=login')->assertRedirect(route('password.confirm'));
        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
    }

    /**
     * Found by a host middleware ahead of TrackHostSession, the guard keeps
     * its user and says so no more in the request: the settling before it
     * mustn't forget them. Another guard's provider, or the same provider
     * holding someone else, is all one.
     */
    #[DataProvider('otherGuards')]
    public function test_a_confirmation_for_another_guards_user_found_ahead_of_the_middleware_doesnt_count(string $guard): void
    {
        config(['testing.find_early' => [$guard]]);
        $app = $this->registerApp('app');
        $grace = User::fixture('Grace');
        $grace->update(['password' => 'graces-own']);
        $signedInAt = $this->signInHalfAnHourAgo(User::fixture('Ada'));
        $this->post("/{$guard}/login/".$grace->getKey())->assertOk();
        $this->app['auth']->forgetGuards();

        $this->post("/{$guard}/confirm-password", ['password' => 'graces-own'])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->get($this->authorizeUrl($app).'&prompt=login')->assertRedirect(route('password.confirm'));
        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
    }

    /** @return array<string, array{string}> */
    public static function otherGuards(): array
    {
        return ['a guard of its own provider' => ['staff'], 'a guard of the same provider' => ['admin']];
    }

    /** Found early too, the owner on another guard of theirs settles nothing away: their confirmation counts. */
    public function test_the_owners_confirmation_on_another_guard_found_ahead_of_the_middleware_counts(): void
    {
        config(['testing.find_early' => ['admin']]);
        $ada = User::fixture('Ada');
        $this->signInHalfAnHourAgo($ada);
        $this->post('/admin/login/'.$ada->getKey())->assertOk();
        $this->app['auth']->forgetGuards();

        $this->post('/admin/confirm-password', ['password' => 'password'])->assertOk();

        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at);
    }

    /** Another provider's user with the owner's ID is someone else: it may be another table's. */
    public function test_a_confirmation_on_another_guard_for_a_user_with_the_owners_id_doesnt_count(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $signedInAt = $this->signInHalfAnHourAgo($ada);
        $this->post('/staff/login/'.$ada->getKey())->assertOk();
        $this->app['auth']->forgetGuards();

        $this->post('/staff/confirm-password', ['password' => 'password'])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->get($this->authorizeUrl($app).'&prompt=login')->assertRedirect(route('password.confirm'));
        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
    }

    public function test_a_confirmation_on_another_guard_of_the_same_users_for_the_owner_counts(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $this->signInHalfAnHourAgo($ada);
        $this->post('/admin/login/'.$ada->getKey())->assertOk();
        $this->app['auth']->forgetGuards();

        $this->post('/admin/confirm-password', ['password' => 'password'])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at);
        $this->assertStringContainsString('code=', (string) $this->get($this->authorizeUrl($app).'&max_age=60')->headers->get('Location'));
    }

    /** A session guard without a provider has the default one, the owner's: as admin above. */
    public function test_a_confirmation_on_a_session_guard_without_a_provider_for_the_owner_counts(): void
    {
        $ada = User::fixture('Ada');
        $this->signInHalfAnHourAgo($ada);
        $this->post('/plain/login/'.$ada->getKey())->assertOk();
        $this->app['auth']->forgetGuards();

        $this->post('/plain/confirm-password', ['password' => 'password'])->assertOk();

        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at);
    }

    /** A guard of the host's own driver that makes a session guard and names no provider has the default one, the owner's: as plain above. */
    public function test_a_confirmation_on_a_custom_session_guard_without_a_provider_for_the_owner_counts(): void
    {
        $ada = User::fixture('Ada');
        $this->signInHalfAnHourAgo($ada);
        $this->post('/custom/login/'.$ada->getKey())->assertOk();
        $this->app['auth']->forgetGuards();

        $this->post('/custom/confirm-password', ['password' => 'password'])->assertOk();

        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at);
    }

    /** A guard of the host's own that isn't a session guard and names no provider may find its users anywhere: never the owner. */
    public function test_a_confirmation_on_a_custom_guard_without_a_provider_doesnt_count(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $signedInAt = $this->signInHalfAnHourAgo($ada);

        $this->post('/token/confirm-password', ['password' => 'password'], ['X-User' => (string) $ada->getKey()])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->get($this->authorizeUrl($app).'&prompt=login')->assertRedirect(route('password.confirm'));
        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
    }

    /** On a database provider too: the plain guard's provider is another instance of the same connection and table. */
    #[DefineEnvironment('onADatabaseProvider')]
    public function test_a_confirmation_on_a_session_guard_without_a_provider_for_the_owner_counts_on_a_database_provider(): void
    {
        $ada = User::fixture('Ada');
        $this->signInHalfAnHourAgo($ada);
        $this->post('/plain/login/'.$ada->getKey())->assertOk();
        $this->app['auth']->forgetGuards();

        $this->post('/plain/confirm-password', ['password' => 'password'])->assertOk();

        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at);
    }

    /** A guard of the host's own driver that names no provider but is built on another table's: its user with the owner's ID is someone else. */
    public function test_a_confirmation_on_a_custom_session_guard_on_another_table_for_the_owners_id_doesnt_count(): void
    {
        Staff::createTable();
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $staff = Staff::query()->forceCreate(['id' => $ada->getKey(), 'email' => 'one@staff.test', 'password' => 'staff-password']);
        $signedInAt = $this->signInHalfAnHourAgo($ada);
        $this->post('/staffown/login/'.$staff->getKey())->assertOk();
        $this->app['auth']->forgetGuards();

        $this->post('/staffown/confirm-password', ['email' => 'one@staff.test', 'password' => 'staff-password'])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->get($this->authorizeUrl($app).'&prompt=login')->assertRedirect(route('password.confirm'));
        $this->assertEquals($signedInAt, $this->hostSession()->password_verified_at);
    }

    /** lanyard.guard is the owner's own, whatever its driver is named and whether or not it names a provider. */
    #[DefineEnvironment('withTheGuardOfTheHostsOwnDriver')]
    public function test_the_owners_confirmation_on_a_lanyard_guard_of_the_hosts_own_driver_counts(): void
    {
        $app = $this->registerApp('app');
        $this->signInHalfAnHourAgo(User::fixture('Ada'));
        $this->app['auth']->forgetGuards();
        $this->get('/dashboard')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->post('/confirm-password', ['password' => 'password'])->assertSessionHasNoErrors();

        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at);
        $this->assertStringContainsString('code=', (string) $this->get($this->authorizeUrl($app).'&prompt=login')->headers->get('Location'));
    }

    public function test_the_owners_own_confirmation_after_switching_back_counts(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $this->signInHalfAnHourAgo($ada);
        $this->switchTo(User::fixture('Mallory'));
        $this->get('/dashboard')->assertOk();
        $this->switchTo($ada);
        $this->get('/dashboard')->assertOk();

        $this->post('/confirm-password', ['password' => 'password'])->assertSessionHasNoErrors();

        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at);
        $this->assertStringContainsString('code=', (string) $this->get($this->authorizeUrl($app).'&max_age=60')->headers->get('Location'));
    }

    /** Back to the owner by the time the impersonating request was done: their own confirmation later, where the middleware doesn't look, counts. */
    public function test_the_owners_own_confirmation_after_a_per_request_impersonation_counts(): void
    {
        $ada = User::fixture('Ada');
        $this->signInHalfAnHourAgo($ada);
        $this->get('/as/dashboard?as='.User::fixture('Mallory')->getKey())->assertOk();
        $this->app['auth']->forgetGuards();

        $this->post('/confirm-password-outside-the-group', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->get('/dashboard')->assertOk();

        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at);
    }

    /** Switched back where the middleware doesn't look: settled as the owner's when it next does, before the confirmation. */
    public function test_the_owners_own_confirmation_after_a_switch_back_outside_the_group_counts(): void
    {
        $ada = User::fixture('Ada');
        $this->signInHalfAnHourAgo($ada);
        $this->switchTo(User::fixture('Mallory'));
        $this->switchTo($ada, outsideTheGroup: true);

        $this->post('/confirm-password', ['password' => 'password'])->assertSessionHasNoErrors();

        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at);
    }

    /** Auth::login($original) ending an impersonation fires a Login, which checked no password. */
    public function test_a_login_back_to_the_owner_from_someone_else_claims_no_password(): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $this->signInHalfAnHourAgo($ada);

        $this->switchTo(User::fixture('Mallory'));
        $this->post('/log-in-as/'.$ada->getKey())->assertOk();
        $this->app['auth']->forgetGuards();

        $this->get($this->authorizeUrl($app))->assertRedirect(route('password.confirm'));
        $this->assertSame((string) $ada->getKey(), $this->hostSession()->user_id);
        $this->assertNull($this->hostSession()->password_verified_at);
    }

    /** @return int when the password was proved */
    private function signInHalfAnHourAgo(User $user): int
    {
        $this->signIn($user);
        $signedInAt = now()->getTimestamp();
        $this->travel(30)->minutes();

        return $signedInAt;
    }

    private function switchTo(User $user, bool $outsideTheGroup = false): void
    {
        $this->post(($outsideTheGroup ? '/switch-outside-the-group-to/' : '/switch-to/').$user->getKey())->assertOk();
        $this->app['auth']->forgetGuards();
    }
}
