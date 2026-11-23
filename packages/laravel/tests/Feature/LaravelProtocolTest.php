<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Lanyard\Laravel\LaravelSessions;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\TestCase;
use Lanyard\Sessions\IdpSessions;
use Lanyard\Testing\ProtocolConformance;
use Symfony\Component\HttpFoundation\Response;

/**
 * The shared protocol suite through Laravel's own auth: the host's sign-in
 * form, its sign out, and its password confirmation as the step-up. A host
 * with one level (aal1) skips the two tests that ask for a level above the
 * session.
 */
final class LaravelProtocolTest extends TestCase
{
    use ProtocolConformance;

    protected function lanyardUser(): Authenticatable
    {
        return User::fixture();
    }

    /** In a browser of their own, through the host's sign-in form. */
    protected function signInAt(Authenticatable $user, string $acr): void
    {
        $this->assertSame('aal1', $acr, 'The host has one level.');
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->post('/login', ['email' => $user->getAttribute('email'), 'password' => 'password'])->assertRedirect('/dashboard');
    }

    /**
     * The host's password confirmation, which writes PHP's time(), then back
     * to the authorize request.
     *
     * @param  TestResponse<Response>  $challenge
     * @return TestResponse<Response>
     */
    protected function answerStepUp(TestResponse $challenge): TestResponse
    {
        $challenge->assertRedirect(route('password.confirm'));

        $confirmed = $this->post('/confirm-password', ['password' => 'password']);

        return $this->get((string) $confirmed->headers->get('Location'));
    }

    /** As Breeze's sign out does. */
    protected function endHostSessionTheHostsWay(): void
    {
        $this->post('/logout')->assertRedirect('/');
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

    /** As Breeze's reset does, in a browser of their own: a link's token through Laravel's broker, then the host fires PasswordReset. */
    protected function changePasswordTheHostsWay(Authenticatable $user): void
    {
        $this->assertInstanceOf(User::class, $user);
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->post('/reset-password', [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ])->assertRedirect('/login');
    }
}
