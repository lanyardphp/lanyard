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

    /**
     * Nothing the account counts on can confirm (its password turned off,
     * with nothing else beside it), so Keyring refuses the confirm with a
     * 403. The client hears access_denied, and the person isn't left on an
     * error page here.
     */
    public function test_a_max_age_nothing_the_account_counts_on_can_confirm_sends_access_denied_to_the_client(): void
    {
        $client = $this->registerApp('app');
        $this->inABrowserOf(User::withPasswordOnly());
        $this->travel(2)->minutes();
        Keyring::allowPasswordsWhen(fn () => false);

        $response = $this->get($this->authorizeUrl($client, ['max_age' => '60']));

        $response->assertRedirectContains('https://app.example/callback?');
        $this->assertSame('access_denied', $this->redirectQuery($response)['error'] ?? null);
    }

    /** A level the account can't reach with what it has, and no enrollment page to send the person to add it: Keyring's 403 is access_denied too. */
    public function test_a_level_with_nowhere_to_enroll_for_it_sends_access_denied_to_the_client(): void
    {
        config(['keyring.enrollment_url' => null]);
        $client = $this->registerApp('app');
        $this->inABrowserOf(User::withPasswordOnly());

        $response = $this->get($this->authorizeUrl($client, ['acr_values' => 'aal2']));

        $response->assertRedirectContains('https://app.example/callback?');
        $this->assertSame('access_denied', $this->redirectQuery($response)['error'] ?? null);
    }

    public function test_prompt_none_that_nothing_can_confirm_still_gets_login_required(): void
    {
        $client = $this->registerApp('app');
        $this->inABrowserOf(User::withPasswordOnly());
        $this->travel(2)->minutes();
        Keyring::allowPasswordsWhen(fn () => false);

        $response = $this->get($this->authorizeUrl($client, ['max_age' => '60', 'prompt' => 'none']));

        $this->assertSame('login_required', $this->redirectQuery($response)['error'] ?? null);
    }
}
