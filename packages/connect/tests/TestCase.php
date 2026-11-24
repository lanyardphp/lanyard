<?php

namespace Lanyard\Connect\Tests;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Lanyard\Connect\ConnectServiceProvider;
use Lanyard\Connect\Http\Middleware\RequireRecentVerification;
use Lanyard\Connect\Tests\Fixtures\User;
use Orchestra\Testbench\TestCase as Testbench;
use Symfony\Component\HttpFoundation\Response;

use function Orchestra\Testbench\load_migration_paths;

/**
 * The connector in a bare Laravel app: users with nothing but an ID, a page
 * for guests and signed-in people, and one behind step-up.
 */
abstract class TestCase extends Testbench
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [ConnectServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    /** Routes only take the providers configured when the app boots. */
    protected function withTwoProviders(Application $app): void
    {
        $app['config']->set('lanyard-connect.providers.other', []);
    }

    /**
     * Registered for RefreshDatabase's one migration per run, as lanyard's
     * and laravel's suites do. loadMigrationsFrom() would also roll them back
     * after each test, through an artisan command that asks to confirm once a
     * test has switched the app to production (pgsql and mysql only: Testbench
     * skips that on SQLite in memory).
     */
    protected function defineDatabaseMigrations(): void
    {
        load_migration_paths($this->app, [__DIR__.'/Fixtures/migrations']);
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('web')->group(function () {
            Route::get('/', fn () => auth()->check() ? 'Signed in as '.auth()->id() : 'Guest');
            Route::get('/private', fn () => 'Private')->middleware('auth');
            Route::get('/danger', fn () => 'Danger zone')->middleware(['auth', RequireRecentVerification::class]);
            Route::get('/very-dangerous', fn () => 'Very dangerous')->middleware(['auth', RequireRecentVerification::class.':60']);
        });
    }

    /** The app's own password login, as Breeze's LoginRequest does it. */
    protected function definePasswordLogin(): void
    {
        Route::middleware(['web', 'guest'])->post('/login', function (Request $request) {
            if (! Auth::attempt($request->only('email', 'password'))) {
                throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
            }

            $request->session()->regenerate();

            return redirect('/');
        });
    }

    /** The app's own password confirmation, as Breeze's ConfirmablePasswordController does it. */
    protected function definePasswordConfirmation(): void
    {
        Route::middleware(['web', 'auth'])->group(function () {
            Route::get('/confirm-password', fn () => 'Confirm your password')->name('password.confirm');
            Route::post('/confirm-password', function (Request $request) {
                if (! Auth::guard('web')->validate(['email' => data_get($request->user(), 'email'), 'password' => $request->input('password')])) {
                    throw ValidationException::withMessages(['password' => 'The provided password is incorrect.']);
                }

                $request->session()->passwordConfirmed();

                return redirect()->intended('/');
            });
        });
    }

    /**
     * Acting as a user is acting as one who has just confirmed their
     * password, as the link routes ask (routes.link_middleware). The tests
     * of that confirmation sign in with the password instead.
     */
    public function be(Authenticatable $user, $guard = null)
    {
        parent::be($user, $guard);

        return $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    }

    /**
     * The authorize URL a response sends the browser to, as its query.
     *
     * @param  TestResponse<Response>  $response
     * @return array<string, string>
     */
    protected function authorizeQuery(TestResponse $response, string $issuer = 'https://idp.example'): array
    {
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith("{$issuer}/authorize?", $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }

    /**
     * The provider's answer to an authorize request: a code whose token
     * response holds an ID token for the request's nonce.
     *
     * @param  array<string, string>  $query  the authorize request's
     * @param  array<string, mixed>  $claims  merged over the ID token's
     * @param  array<string, string|null>  $response  merged over the authorization response; null leaves one out
     * @return TestResponse<Response>
     */
    protected function answer(FakeIdp $idp, array $query, array $claims = [], array $response = []): TestResponse
    {
        $idp->tokenResponse = [
            'token_type' => 'Bearer', 'access_token' => 'at', 'expires_in' => 300,
            'id_token' => $idp->idToken(['nonce' => $query['nonce'], ...$claims]),
        ];

        // At the redirect URI the request named, as the provider sends it.
        return $this->get($query['redirect_uri'].'?'.http_build_query(['code' => 'the-code', 'state' => $query['state'], 'iss' => $idp->issuer, ...$response]));
    }

    /**
     * @param  array<string, mixed>  $claims  merged over the ID token's
     * @return TestResponse<Response>
     */
    protected function signIn(FakeIdp $idp, array $claims = []): TestResponse
    {
        $login = $idp->provider === 'default' ? '/login' : "/login/{$idp->provider}";

        return $this->answer($idp, $this->authorizeQuery($this->get($login), $idp->issuer), $claims);
    }

    /** @return TestResponse<Response> */
    protected function postLogoutToken(string $token, ?string $provider = null): TestResponse
    {
        return $this->post('/api/oidc/backchannel-logout'.($provider === null ? '' : "/{$provider}"), ['logout_token' => $token]);
    }
}
