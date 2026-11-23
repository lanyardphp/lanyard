<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Lanyard\Laravel\Proof;
use Lanyard\Laravel\Proofs;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;

/**
 * A proof lands only on this browser's live session of the person it
 * names, while that person is the guard's user: never on another person's
 * session, never on one that ended, never on a later sign in than the one
 * it was held for, and never from anything a request sends.
 */
final class ProofsTest extends TestCase
{
    use SignsIn;

    /** Times are compared to the second: a request that crosses one mustn't fail the test. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    public function test_a_proof_for_someone_else_lands_nowhere(): void
    {
        $ada = User::fixture('Ada');
        $this->signIn($ada);

        app(Proofs::class)->record(User::fixture('Grace'), Proof::oneTimeCode());

        $this->assertNull($this->hostSession()->proofs);
    }

    public function test_a_proof_on_a_browser_whose_session_is_someone_elses_lands_nowhere(): void
    {
        $ada = User::fixture('Ada');
        $mallory = User::fixture('Mallory');
        $this->signIn($ada);

        Auth::guard('web')->setUser($mallory);
        app(Proofs::class)->record($mallory, Proof::oneTimeCode());
        app(Proofs::class)->record($ada, Proof::oneTimeCode());

        $this->assertNull($this->hostSession()->proofs);
    }

    public function test_a_proof_for_a_session_that_ended_lands_nowhere(): void
    {
        $ada = User::fixture();
        $this->signIn($ada);
        $this->inBrowser('second')->signIn($ada);
        $this->inBrowser('first')->post('/logout-other-devices', ['password' => 'password']);

        // The second browser's request in flight as its session ended.
        $this->inBrowser('second');
        Auth::guard('web')->setUser($ada);
        app(Proofs::class)->record($ada, Proof::oneTimeCode());

        $this->assertNotNull($this->hostSession()->ended_at);
        $this->assertNull($this->hostSession()->proofs);
    }

    public function test_a_proof_held_for_a_sign_in_that_doesnt_come_in_its_request_is_forgotten(): void
    {
        $ada = User::fixture();
        $this->post('/passkeys/login', ['email' => $ada->email, 'refused' => true])->assertSessionHasErrors('email');

        $this->signIn($ada);

        $this->assertNull($this->hostSession()->proofs);
        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at, 'A password sign in, as nothing stands in for the password any more.');
    }

    /** In the same request: what was held for one person is no part of another's sign in. */
    public function test_a_proof_held_for_someone_else_never_reaches_another_persons_sign_in(): void
    {
        $ada = User::fixture('Ada');

        app(Proofs::class)->recordInsteadOfPassword(User::fixture('Grace'), Proof::passkey(deviceBound: true));
        Auth::guard('web')->login($ada);

        $this->assertNull($this->hostSession()->proofs);
        $this->assertNotNull($this->hostSession()->password_verified_at);
    }

    /** A host's own sign in of someone signed in already: the session it had ends, and the proof goes with the new one. */
    public function test_a_proof_recorded_before_signing_in_again_lands_on_the_new_session(): void
    {
        $ada = User::fixture();
        $this->signIn($ada);
        $replaced = $this->handle();
        $this->travel(10)->minutes();

        app(Proofs::class)->recordInsteadOfPassword($ada, Proof::passkey(deviceBound: true));
        Auth::guard('web')->login($ada);

        $this->assertNotSame($replaced, $this->handle());
        $proofs = json_decode((string) $this->hostSession()->proofs, true);
        $this->assertSame([['hwk', now()->getTimestamp()]], array_map(fn (array $proof) => [$proof['method'], $proof['at']], (array) $proofs));
        $this->assertNull($this->hostSession()->password_verified_at, 'A passkey stood in for the password.');
    }

    /** What stands in for the password stands in for a confirmation made in its own request, not the next one the person makes. */
    public function test_a_password_confirmed_after_a_proof_in_its_place_that_confirmed_nothing_counts(): void
    {
        $this->signIn(User::fixture());
        $this->travel(10)->minutes();
        $this->post('/confirm-with-key')->assertRedirect('/dashboard');
        $this->travel(10)->minutes();

        $this->post('/confirm-password', ['password' => 'password'])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk();

        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at);
    }

    public function test_nothing_a_request_sends_records_a_proof(): void
    {
        $ada = User::fixture();
        $app = $this->registerApp('app');
        $input = ['amr' => ['otp', 'hwk'], 'acr' => 'aal3', 'lanyard_laravel_held' => [['user' => (string) $ada->getKey()]], 'lanyard_laravel' => ['confirmed_without_password' => true]];

        $this->withCookies(['lanyard_laravel_held' => 'otp'])->post('/login', ['email' => $ada->email, 'password' => 'password', ...$input])->assertRedirect('/dashboard');
        $this->get('/dashboard?'.http_build_query($input))->assertOk();
        $this->get($this->authorizeUrl($app).'&'.http_build_query($input))->assertRedirect();

        $this->assertNull($this->hostSession()->proofs);
        $this->assertEquals(now()->getTimestamp(), $this->hostSession()->password_verified_at);
        $actions = collect(app('router')->getRoutes()->getRoutes())->map(fn (Route $route) => $route->getActionName());
        $this->assertSame([], $actions->filter(fn (string $action) => preg_match('/^Lanyard\\\\Laravel\\\\(?!Tests\\\\)/', $action) === 1)->values()->all(), 'The adapter has no route of its own.');
    }
}
