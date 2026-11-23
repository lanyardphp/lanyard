<?php

namespace Tests\Feature\Oidc;

use App\Models\User;
use App\Providers\KeyringServiceProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Keyring\Contracts\SessionRegistry;
use Keyring\Enums\Assurance;
use Keyring\Facades\Keyring;
use Keyring\Models\Authenticator;
use Keyring\Sessions\Sessions;
use Lanyard\Testing\ProtocolConformance;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Lanyard's shared protocol suite against this app as it's configured:
 * its routes under /oauth, its lanyard_ tables, Keyring as it sets it up
 * (everyone needs a second factor), with security keys whose maker vouches
 * for them (SECURITY_KEY_ATTESTATION), so its strongest level is in reach.
 */
class LanyardConformanceTest extends TestCase
{
    use ProtocolConformance, RefreshDatabase;

    private const string YUBIKEY = '2fc0579f-8113-47ea-b116-bb5a8db9202a';

    protected function setUp(): void
    {
        parent::setUp();

        config(['security_keys' => ['attestation' => true, 'models' => []]]);
        new KeyringServiceProvider($this->app)->boot();
    }

    /** Someone with a password and an attested security key. */
    protected function lanyardUser(): Authenticatable
    {
        $user = User::factory()->create();
        Authenticator::factory()->securityKey()->attested(self::YUBIKEY)->default()->for($user, 'authenticatable')->create();

        return $user;
    }

    protected function signInAt(Authenticatable $user, string $acr): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->actingAs($user)->withAssurance(Assurance::fromName($acr));
    }

    /**
     * Keyring's challenge: the security key (its proof faked, Keyring's own
     * way), and the password when Keyring wants a fresh verification of both.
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

    protected function endHostSessionTheHostsWay(): void
    {
        app(SessionRegistry::class)->revoke($this->registryId());
    }

    /** As Keyring moves one (Sessions::reregister): the new record names the one the session started on. */
    protected function moveHostSession(): void
    {
        $registry = app(SessionRegistry::class);
        $before = $registry->find($this->registryId()) ?? $this->fail('No Keyring session to move.');
        $moved = $before->with(['id' => Str::random(40), 'origin' => $before->origin()]);

        $this->assertTrue($registry->replace($before->id, $moved));
        $this->withSession([Sessions::KEY => $moved->id]);
    }

    protected function lapseHostSession(): void
    {
        app(SessionRegistry::class)->update($this->registryId(), ['expiresAt' => now()->getTimestamp()]);
    }

    private function registryId(): string
    {
        $id = session(Sessions::KEY);

        return is_string($id) ? $id : $this->fail('This browser has no Keyring session.');
    }

    /** This app's password change (Keyring's, through its UpdateUserPassword), fresh from proving the security key. */
    protected function changePasswordTheHostsWay(Authenticatable $user): void
    {
        $this->assertInstanceOf(User::class, $user);

        $this->verifiedWith($user->authenticators()->sole())->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'a-new-long-passphrase',
            'password_confirmation' => 'a-new-long-passphrase',
        ])->assertRedirect();
    }
}
