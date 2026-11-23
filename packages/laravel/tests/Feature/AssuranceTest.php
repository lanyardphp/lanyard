<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Http\Request;
use Lanyard\Assurance\AssuranceRequirement;
use Lanyard\Assurance\AuthenticationContext;
use Lanyard\Contracts\Assurance;
use Lanyard\Laravel\Category;
use Lanyard\Laravel\Proof;
use Lanyard\Laravel\Proofs;
use Lanyard\Laravel\Tests\Fixtures\OwnFactors;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;

/**
 * acr, amr and auth_time from what the session proved, by Keyring's rules,
 * on a host that declares all three levels: the password a sign in counts,
 * and what the host recorded through Proofs. auth_time is the oldest of the
 * proofs amr lists; with a requirement's moment, only proofs since count.
 */
final class AssuranceTest extends TestCase
{
    use SignsIn;

    /** Times are compared to the second: a request that crosses one mustn't fail the test. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('lanyard-laravel.levels', ['aal1' => 'password.confirm', 'aal2' => 'code.confirm', 'aal3' => 'code.confirm']);
    }

    public function test_a_password_alone_is_aal1(): void
    {
        $this->signIn(User::fixture());

        $this->assertContext('aal1', ['pwd'], now()->getTimestamp());
    }

    public function test_a_password_and_a_code_are_aal2_from_when_the_password_was_proved(): void
    {
        $user = User::fixture();
        $this->signIn($user);
        $signedInAt = now()->getTimestamp();
        $this->travel(1)->minutes();

        app(Proofs::class)->record($user, Proof::oneTimeCode());

        $this->assertContext('aal2', ['pwd', 'otp', 'mfa'], $signedInAt);
    }

    public function test_a_code_asked_for_before_the_sign_in_counts_for_it(): void
    {
        $this->post('/login-with-code', ['email' => User::fixture()->email, 'password' => 'password', 'code' => OwnFactors::CODE])->assertRedirect('/dashboard');

        $this->assertContext('aal2', ['pwd', 'otp', 'mfa'], now()->getTimestamp());
    }

    public function test_a_passkey_alone_is_aal2_and_no_password(): void
    {
        $this->post('/login-with-key', ['email' => User::fixture()->email])->assertRedirect('/dashboard');

        $this->assertContext('aal2', ['swk', 'mfa'], now()->getTimestamp());
        $this->assertNull($this->hostSession()->password_verified_at);
    }

    public function test_an_attested_device_bound_key_is_aal3(): void
    {
        $this->post('/login-with-key', ['email' => User::fixture()->email, 'device_bound' => true, 'attested' => true])->assertRedirect('/dashboard');

        $this->assertContext('aal3', ['hwk', 'mfa'], now()->getTimestamp());
    }

    /** A key nothing vouches for, or one that syncs, reaches aal2 and no higher, with the password too. */
    public function test_a_key_without_an_attestation_stays_at_aal2(): void
    {
        $user = User::fixture();
        $this->post('/login-with-key', ['email' => $user->email, 'device_bound' => true])->assertRedirect('/dashboard');
        app(Proofs::class)->record($user, Proof::password());

        $this->assertSame('aal2', $this->context()->acr);
    }

    /** NIST takes a password or a biometric only beside something the person has: two such are still aal1. */
    public function test_two_factors_without_something_the_person_has_stay_at_aal1(): void
    {
        $user = User::fixture();
        $this->signIn($user);

        app(Proofs::class)->record($user, new Proof('fpt', [Category::Inherence]));

        $this->assertSame('aal1', $this->context()->acr);
        $this->assertFalse(app(Assurance::class)->meets($this->request(), new AssuranceRequirement('aal2', null)));
    }

    public function test_an_emailed_code_adds_nothing(): void
    {
        $user = User::fixture();
        $this->signIn($user);
        $signedInAt = now()->getTimestamp();
        $this->travel(1)->minutes();

        app(Proofs::class)->record($user, Proof::emailedCode());

        $this->assertContext('aal1', ['pwd'], $signedInAt);
        $this->assertFalse(app(Assurance::class)->meets($this->request(), new AssuranceRequirement('aal2', null)));
    }

    /** As Keyring's step-up docs say: at aal1, the newest factor alone, never a second one beside it that the level doesn't need. */
    public function test_on_a_host_without_aal2_a_second_factor_makes_aal1_on_its_own(): void
    {
        config(['lanyard-laravel.levels' => ['aal1' => 'password.confirm']]);
        $user = User::fixture();
        $this->signIn($user);
        $this->travel(1)->minutes();

        app(Proofs::class)->record($user, Proof::oneTimeCode());

        $this->assertContext('aal1', ['otp'], now()->getTimestamp());
    }

    public function test_with_a_requirements_moment_only_what_was_proved_since_counts(): void
    {
        $user = User::fixture();
        $this->signIn($user);
        $this->travel(2)->minutes();
        app(Proofs::class)->record($user, Proof::oneTimeCode());
        $since = now()->getTimestamp() - 60;

        $this->assertContext('aal1', ['otp'], now()->getTimestamp(), new AssuranceRequirement('aal1', $since));
        $this->assertFalse(app(Assurance::class)->meets($this->request(), new AssuranceRequirement('aal2', $since)));
        $this->assertTrue(app(Assurance::class)->meets($this->request(), new AssuranceRequirement('aal2', null)));
    }

    /** @param  list<string>  $amr */
    private function assertContext(string $acr, array $amr, int $authTime, ?AssuranceRequirement $requirement = null): void
    {
        $this->assertEquals(new AuthenticationContext($acr, $amr, $authTime), $this->context($requirement));
    }

    private function context(?AssuranceRequirement $requirement = null): AuthenticationContext
    {
        return app(Assurance::class)->context($this->request(), $requirement ?? new AssuranceRequirement('aal1', null));
    }

    /** A request in this browser, as the authorize endpoint gets it. */
    private function request(): Request
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session']->driver());

        return $request;
    }
}
