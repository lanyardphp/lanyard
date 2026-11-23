<?php

namespace Lanyard\Keyring\Tests\Feature;

use Keyring\Facades\Keyring;
use Lanyard\Keyring\Tests\Fixtures\User;
use Lanyard\Keyring\Tests\SignsIn;
use Lanyard\Keyring\Tests\TestCase;

/** Keyring's confirm behind the authorize endpoint, which records each factor when it's proved. */
final class StepUpTest extends TestCase
{
    use SignsIn;

    /**
     * As Keyring's step-up docs count a max_age: from max_age seconds ago,
     * or from when the request first arrived when that's earlier. So a
     * confirm whose factors are further apart than max_age still meets it,
     * and auth_time is its oldest factor.
     */
    public function test_a_confirm_slower_than_max_age_is_not_asked_for_again(): void
    {
        $this->freezeSecond();
        $client = $this->registerApp('app');
        $this->inABrowserOf(User::fixture());
        $this->travel(2)->minutes();
        $url = $this->authorizeUrl($client, ['max_age' => '60']);

        $this->get($url)->assertRedirect(route('keyring.confirm.challenge'));
        Keyring::fake()->pass('security-key');
        $this->post(route('keyring.confirm.verify', 'security-key'))->assertRedirect(route('keyring.confirm.challenge'));
        $keyProvedAt = now()->getTimestamp();
        $this->travel(61)->seconds();
        $this->post(route('keyring.confirm.verify', 'password'), ['password' => 'password'])->assertRedirect($url);

        $code = $this->redirectQuery($this->get($url))['code'] ?? $this->fail('Asked to confirm again.');

        $this->assertSame((string) $keyProvedAt, $this->claim($this->redeem($client, $code)->json('id_token'), 'auth_time'));
    }
}
