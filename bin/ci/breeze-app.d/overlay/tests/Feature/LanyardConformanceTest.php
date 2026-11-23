<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Lanyard\Laravel\LaravelSessions;
use Lanyard\Sessions\IdpSessions;
use Lanyard\Testing\ProtocolConformance;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Lanyard's shared protocol suite in a fresh Breeze app (bin/ci/breeze-app),
 * through Breeze's own sign-in form, password confirmation and sign out.
 * Breeze adds no second factor, so the app declares one level, aal1, and the
 * suite's two tests that ask for a level above the session skip.
 */
final class LanyardConformanceTest extends TestCase
{
    use ProtocolConformance;
    use RefreshDatabase;

    public function test_discovery_lists_aal1_alone(): void
    {
        $this->getJson('/.well-known/openid-configuration')
            ->assertOk()
            ->assertJsonPath('acr_values_supported', ['aal1']);
    }

    protected function lanyardUser(): Authenticatable
    {
        return User::factory()->create();
    }

    /** In a browser of their own, through Breeze's sign-in form. */
    protected function signInAt(Authenticatable $user, string $acr): void
    {
        $this->assertSame('aal1', $acr, 'A Breeze app has one level.');
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->post(route('login'), ['email' => $user->getAttribute('email'), 'password' => 'password'])
            ->assertRedirect(route('dashboard', absolute: false));
    }

    /**
     * Breeze's password confirmation, which writes PHP's time(), then back to
     * the authorize request.
     *
     * @param  TestResponse<Response>  $challenge
     * @return TestResponse<Response>
     */
    protected function answerStepUp(TestResponse $challenge): TestResponse
    {
        $challenge->assertRedirect(route('password.confirm'));

        $confirmed = $this->post(route('password.confirm'), ['password' => 'password']);

        return $this->get((string) $confirmed->headers->get('Location'));
    }

    /** Breeze's sign out. */
    protected function endHostSessionTheHostsWay(): void
    {
        $this->post(route('logout'))->assertRedirect('/');
    }

    /** The session ID regenerates, as at every sign in: the handle stays, so the IdP session does. */
    protected function moveHostSession(): void
    {
        $this->app['session']->driver()->regenerate();
    }

    /** Unseen for longer than the Laravel session lives: only the sweep notices. */
    protected function lapseHostSession(): void
    {
        DB::table('lanyard_host_sessions')
            ->where('handle_hash', IdpSessions::hashOf((string) session(LaravelSessions::HANDLE)))
            ->update(['last_seen_at' => now()->getTimestamp() - config('session.lifetime') * 60 - 61]);
    }

    /** Breeze's password reset, in a browser of their own: a link's token, then its NewPasswordController, which fires PasswordReset. */
    protected function changePasswordTheHostsWay(Authenticatable $user): void
    {
        $this->assertInstanceOf(User::class, $user);
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->post(route('password.store'), [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ])->assertRedirect(route('login'));
    }
}
