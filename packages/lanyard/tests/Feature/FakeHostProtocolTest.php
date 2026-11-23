<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Testing\TestResponse;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\Testing\FakeHost;
use Lanyard\Testing\ProtocolConformance;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class FakeHostProtocolTest extends TestCase
{
    use ProtocolConformance;

    protected function lanyardUser(): Authenticatable
    {
        return User::fixture();
    }

    protected function signInAt(Authenticatable $user, string $acr): void
    {
        $this->fakeHost()->signIn($user, $acr);
    }

    /**
     * @param  TestResponse<Response>  $challenge
     * @return TestResponse<Response>
     */
    protected function answerStepUp(TestResponse $challenge): TestResponse
    {
        $challenge->assertRedirect(FakeHost::STEP_UP_PATH);
        $this->fakeHost()->raise('high');

        return $this->get(redirect()->getIntendedUrl());
    }

    protected function endHostSessionTheHostsWay(): void
    {
        $this->fakeHost()->endTheHostsWay();
    }

    protected function moveHostSession(): void
    {
        $this->fakeHost()->move();
    }

    protected function lapseHostSession(): void
    {
        $this->fakeHost()->lapse();
    }

    private function fakeHost(): FakeHost
    {
        return app(FakeHost::class);
    }

    /** The fake host hears of no change itself: it calls the API, as a host does for any change its adapter doesn't. */
    protected function changePasswordTheHostsWay(Authenticatable $user): void
    {
        app(SecurityEvents::class)->credentialChanged((string) $user->getAuthIdentifier(), 'password', 'update');
    }
}
