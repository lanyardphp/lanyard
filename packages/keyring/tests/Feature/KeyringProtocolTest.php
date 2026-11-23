<?php

namespace Lanyard\Keyring\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Keyring\Contracts\SessionRegistry;
use Keyring\Enums\Assurance;
use Keyring\Facades\Keyring;
use Keyring\Sessions\Sessions;
use Lanyard\Keyring\Tests\Fixtures\UpdatePassword;
use Lanyard\Keyring\Tests\Fixtures\User;
use Lanyard\Keyring\Tests\TestCase;
use Lanyard\Testing\ProtocolConformance;
use Symfony\Component\HttpFoundation\Response;

/** The shared protocol suite through Keyring: its sessions, its levels and its own step-up page. */
final class KeyringProtocolTest extends TestCase
{
    use ProtocolConformance;

    protected function lanyardUser(): Authenticatable
    {
        return User::fixture();
    }

    protected function signInAt(Authenticatable $user, string $acr): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->actingAs($user)->withAssurance(Assurance::fromName($acr));
    }

    /**
     * Keyring's challenge: the security key (its proof faked, Keyring's own
     * way), which reaches AAL3 with the password proved at sign in, and the
     * password again when Keyring wants a fresh verification of both.
     *
     * @param  TestResponse<Response>  $challenge
     * @return TestResponse<Response>
     */
    protected function answerStepUp(TestResponse $challenge): TestResponse
    {
        $challenge->assertRedirect(route('keyring.confirm.challenge'));
        Keyring::fake()->pass('security-key');

        $confirmed = $this->post(route('keyring.confirm.verify', 'security-key'));

        if ($confirmed->isRedirect(route('keyring.confirm.challenge'))) {
            $confirmed = $this->post(route('keyring.confirm.verify', 'password'), ['password' => 'password']);
        }

        return $this->get((string) $confirmed->headers->get('Location'));
    }

    /** As "End session" on another device does. */
    protected function endHostSessionTheHostsWay(): void
    {
        app(SessionRegistry::class)->revoke($this->registryId());
    }

    /** As "remember me", a step-up or a cookie session rotating does (Sessions::reregister): the new record names the one the session started on. */
    protected function moveHostSession(): void
    {
        $registry = app(SessionRegistry::class);
        $before = $registry->find($this->registryId()) ?? $this->fail('No Keyring session to move.');
        $moved = $before->with(['id' => Str::random(40), 'origin' => $before->origin()]);

        $this->assertTrue($registry->replace($before->id, $moved));
        $this->withSession([Sessions::KEY => $moved->id]);
    }

    /** Expired: Keyring only notices on the session's next request. */
    protected function lapseHostSession(): void
    {
        app(SessionRegistry::class)->update($this->registryId(), ['expiresAt' => now()->getTimestamp()]);
    }

    private function registryId(): string
    {
        $id = session(Sessions::KEY);

        return is_string($id) ? $id : $this->fail('This browser has no Keyring session.');
    }

    /** Keyring's own password change, through the app's action, fresh from proving the security key. */
    protected function changePasswordTheHostsWay(Authenticatable $user): void
    {
        Keyring::updateUserPasswordsUsing(UpdatePassword::class);
        $this->assertInstanceOf(User::class, $user);

        $this->verifiedWith($user->authenticators()->sole())->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'a-new-long-passphrase',
            'password_confirmation' => 'a-new-long-passphrase',
        ])->assertRedirect();
    }
}
