<?php

namespace Lanyard\Connect\Tests\Feature;

use Lanyard\Connect\OidcClient;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;

class StepUpTest extends TestCase
{
    #[Test]
    public function a_stale_session_goes_back_to_the_provider_with_max_age_and_comes_back_verified(): void
    {
        $idp = new FakeIdp;
        $this->signIn($idp, ['auth_time' => time() - 400]);

        $query = $this->authorizeQuery($this->get('/danger'));
        $this->assertSame('300', $query['max_age']);

        $this->answer($idp, $query, ['auth_time' => time() - 5])->assertRedirect(url('/danger'));
        $this->get('/danger')->assertOk()->assertSee('Danger zone');
    }

    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    public function a_step_up_goes_to_the_session_providers_own_redirect_uri(): void
    {
        new FakeIdp;
        $other = new FakeIdp('other', 'https://other.example');
        $this->signIn($other, ['auth_time' => time() - 400]);

        $query = $this->authorizeQuery($this->get('/danger'), $other->issuer);
        $this->assertSame(url('/auth/callback/other'), $query['redirect_uri']);

        $this->answer($other, $query, ['auth_time' => time() - 5])->assertRedirect(url('/danger'));
        $this->assertSame(url('/auth/callback/other'), $other->tokenRequests[1]['redirect_uri']);
    }

    #[Test]
    public function it_never_trusts_the_provider_to_have_honoured_max_age(): void
    {
        $idp = new FakeIdp;
        $this->signIn($idp, ['auth_time' => time() - 400]);

        $this->answer($idp, $this->authorizeQuery($this->get('/danger')), ['auth_time' => time() - 400])
            ->assertSessionHas('error', 'Sign in failed: The IdP did not verify you in the last 300 seconds.');

        $this->authorizeQuery($this->get('/danger'));
    }

    #[Test]
    public function a_step_up_slower_than_max_age_lets_the_visit_that_asked_through_once(): void
    {
        $idp = new FakeIdp;
        $query = $this->stepUpOnAFrozenClock($idp);
        $sentAt = now()->getTimestamp();

        $this->travel(410)->seconds();

        $this->answer($idp, $query, $this->issuedNow(['auth_time' => $sentAt + 10]))->assertRedirect(url('/danger'));
        $this->get('/danger')->assertOk()->assertSee('Danger zone');

        $this->assertSame('300', $this->authorizeQuery($this->get('/danger'))['max_age']);
    }

    #[Test]
    public function on_a_slow_step_up_only_the_visit_that_asked_gets_through(): void
    {
        $idp = new FakeIdp;
        $query = $this->stepUpOnAFrozenClock($idp);
        $sentAt = now()->getTimestamp();
        $this->travel(410)->seconds();
        $this->answer($idp, $query, $this->issuedNow(['auth_time' => $sentAt + 10]))->assertRedirect(url('/danger'));

        $this->assertSame('60', $this->authorizeQuery($this->get('/very-dangerous'))['max_age']);
        $this->assertSame('300', $this->authorizeQuery($this->get('/danger'))['max_age']);
    }

    #[Test]
    public function the_visit_that_asked_allows_the_providers_leeway(): void
    {
        $idp = new FakeIdp;
        $query = $this->stepUpOnAFrozenClock($idp);
        $sentAt = now()->getTimestamp();
        $this->travel(410)->seconds();

        $this->answer($idp, $query, $this->issuedNow(['auth_time' => $sentAt - 30]))->assertRedirect(url('/danger'));
        $this->get('/danger')->assertOk();
    }

    #[Test]
    public function the_visit_that_asked_back_after_its_sign_in_lapsed_asks_again(): void
    {
        $idp = new FakeIdp;
        $query = $this->stepUpOnAFrozenClock($idp);
        $sentAt = now()->getTimestamp();
        $this->travel(410)->seconds();
        $this->answer($idp, $query, $this->issuedNow(['auth_time' => $sentAt + 10]))->assertRedirect(url('/danger'));

        $this->travel(OidcClient::FLOW_TTL - 410)->seconds();

        $this->authorizeQuery($this->get('/danger'));
    }

    #[Test]
    public function a_session_grows_stale_on_laravels_clock(): void
    {
        $this->signIn(new FakeIdp, ['auth_time' => time() - 5]);
        $this->get('/danger')->assertOk();

        $this->travel(301)->seconds();

        $this->assertSame('300', $this->authorizeQuery($this->get('/danger'))['max_age']);
    }

    #[Test]
    public function a_route_can_ask_for_its_own_max_age(): void
    {
        $this->signIn(new FakeIdp, ['auth_time' => time() - 100]);
        $this->get('/danger')->assertOk();

        $this->assertSame('60', $this->authorizeQuery($this->get('/very-dangerous'))['max_age']);
    }

    #[Test]
    public function the_app_sets_the_default_max_age(): void
    {
        config(['lanyard-connect.max_age' => 30]);
        $this->signIn(new FakeIdp, ['auth_time' => time() - 100]);

        $this->assertSame('30', $this->authorizeQuery($this->get('/danger'))['max_age']);
    }

    /**
     * Signed in long ago, the danger zone sends the person to the provider,
     * on a clock frozen at the second so the moment it sent them is now().
     *
     * @return array<string, string> the authorize request's query
     */
    private function stepUpOnAFrozenClock(FakeIdp $idp): array
    {
        $this->freezeSecond();
        $this->signIn($idp, ['auth_time' => time() - 400]);

        return $this->authorizeQuery($this->get('/danger'));
    }

    /**
     * An ID token's claims issued at Laravel's time, which the test moved.
     *
     * @param  array<string, mixed>  $claims
     * @return array<string, mixed>
     */
    private function issuedNow(array $claims): array
    {
        return ['iat' => now()->getTimestamp(), 'exp' => now()->getTimestamp() + 300, ...$claims];
    }
}
