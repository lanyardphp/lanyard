<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Lanyard\Laravel\LaravelSessions;
use Lanyard\Laravel\Tests\Fixtures\OwnFactors;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\TestCase;
use Lanyard\Sessions\IdpSessions;
use Lanyard\Testing\ProtocolConformance;
use Symfony\Component\HttpFoundation\Response;

/**
 * The shared protocol suite on a host that declares two levels: aal1 from
 * the password, and aal2 from the password and a code of its own, which it
 * records through Proofs at sign in and on its aal2 confirmation. Nothing
 * skips.
 */
final class TwoLevelProtocolTest extends TestCase
{
    use ProtocolConformance;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('lanyard-laravel.levels', ['aal1' => 'password.confirm', 'aal2' => 'code.confirm']);
    }

    public function test_discovery_lists_the_two_declared_levels(): void
    {
        $this->assertSame(['aal1', 'aal2'], $this->get(route('lanyard.discovery'))->json('acr_values_supported'));
    }

    protected function lanyardUser(): Authenticatable
    {
        return User::fixture();
    }

    /** In a browser of their own: the password at aal1, the password and the code at aal2. */
    protected function signInAt(Authenticatable $user, string $acr): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $credentials = ['email' => $user->getAttribute('email'), 'password' => 'password'];

        $signIn = $acr === 'aal2' ? $this->post('/login-with-code', [...$credentials, 'code' => OwnFactors::CODE]) : $this->post('/login', $credentials);

        $signIn->assertRedirect('/dashboard');
    }

    /**
     * The page the host sends the person to, answered: the password
     * confirmation for aal1, the password and the code for aal2. Then back
     * to the authorize request.
     *
     * @param  TestResponse<Response>  $challenge
     * @return TestResponse<Response>
     */
    protected function answerStepUp(TestResponse $challenge): TestResponse
    {
        $page = (string) $challenge->headers->get('Location');
        $this->assertContains($page, [route('password.confirm'), route('code.confirm')]);

        $confirmed = $page === route('code.confirm')
            ? $this->post('/confirm-with-code', ['password' => 'password', 'code' => OwnFactors::CODE])
            : $this->post('/confirm-password', ['password' => 'password']);

        return $this->get((string) $confirmed->headers->get('Location'));
    }

    protected function endHostSessionTheHostsWay(): void
    {
        $this->post('/logout')->assertRedirect('/');
    }

    protected function moveHostSession(): void
    {
        $this->app['session']->driver()->regenerate();
    }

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
