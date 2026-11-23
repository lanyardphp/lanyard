<?php

namespace Tests\Feature\Oidc;

use App\Models\User;
use Keyring\Enums\Assurance;
use Keyring\Facades\Keyring;

/**
 * acr_values and max_age, answered by Keyring's own step-up: its challenge
 * page, then back to the authorize request.
 */
class StepUpTest extends OidcTestCase
{
    public function test_acr_values_aal3_is_out_of_reach_of_an_authenticator_app()
    {
        $response = $this->signedIn()->get($this->authorizeUrl(['acr_values' => 'aal3']));

        // Keyring's answer for a level the account can't meet: add a method that can.
        $response->assertRedirect('/settings/security')->assertSessionHas('status', 'enroll-first');
    }

    public function test_acr_values_aal2_is_met_by_a_password_and_an_authenticator_app()
    {
        $claims = $this->verify($this->signedIn()->exchange($this->codeFor(overrides: ['acr_values' => 'aal2']))->json('id_token'));

        $this->assertSame('aal2', $claims['acr']);
    }

    public function test_acr_values_aal2_on_a_password_only_session_asks_for_the_second_factor()
    {
        $this->actingAs($this->user)->withAssurance(Assurance::AAL1)
            ->get($this->authorizeUrl(['acr_values' => 'aal2']))
            ->assertRedirect(route('keyring.confirm.challenge'));
    }

    public function test_a_session_without_any_verification_is_asked_to_verify()
    {
        // Such as one resumed by "remember me": Keyring keeps no assurance for it.
        $this->actingAs($this->user)->withAssurance(Assurance::None)
            ->get($this->authorizeUrl())
            ->assertRedirect(route('keyring.confirm.challenge'));
    }

    public function test_max_age_asks_again_when_the_last_verification_is_too_old()
    {
        $url = $this->authorizeUrl(['max_age' => '300']);

        $this->signedIn()->freshAt(now()->subMinutes(10))->get($url)
            ->assertRedirect(route('keyring.confirm.challenge'));

        $this->assertStringContainsString('max_age=300', session('url.intended'));
    }

    public function test_max_age_is_met_by_a_recent_verification_and_auth_time_is_that_verification()
    {
        $verifiedAt = now()->subMinute()->startOfSecond();

        $claims = $this->verify($this->signedIn()->freshAt($verifiedAt)->exchange($this->codeFor(overrides: ['max_age' => '300']))->json('id_token'));

        $this->assertSame($verifiedAt->getTimestamp(), $claims['auth_time']);
    }

    public function test_the_challenge_resumes_the_authorize_request_with_a_new_auth_time()
    {
        $url = $this->authorizeUrl(['max_age' => '300']);
        $this->signedIn()->freshAt(now()->subMinutes(10))->get($url)->assertRedirect(route('keyring.confirm.challenge'));
        $authorizeRequest = session('url.intended');

        $this->confirm()->assertRedirect($authorizeRequest);

        $code = $this->redirectQuery($this->get($url))['code'];
        $claims = $this->verify($this->exchange($code)->json('id_token'));

        $this->assertEqualsWithDelta(time(), $claims['auth_time'], 5);
        $this->assertSame('aal2', $claims['acr']);
    }

    /**
     * max_age counts from max_age seconds ago, or from when the request
     * first arrived when that's earlier, as Keyring's step-up docs say: the
     * person isn't sent round again for taking longer than max_age between
     * the code and the password, and auth_time is the oldest of the two.
     */
    public function test_a_confirm_slower_than_max_age_is_not_asked_for_again()
    {
        $this->freezeSecond();
        $url = $this->authorizeUrl(['max_age' => '60']);
        $this->signedIn()->freshAt(now()->subMinutes(10))->get($url)->assertRedirect(route('keyring.confirm.challenge'));
        $authorizeRequest = session('url.intended');

        $this->post(route('keyring.confirm.verify', 'totp'), ['code' => $this->totpCode($this->totp)])
            ->assertRedirect(route('keyring.confirm.challenge'));
        $codeProvedAt = now()->getTimestamp();
        $this->travel(61)->seconds();
        $this->post(route('keyring.confirm.verify', 'password'), ['password' => 'password'])->assertRedirect($authorizeRequest);

        $code = $this->redirectQuery($this->get($url))['code'] ?? $this->fail('Asked to confirm again.');

        $this->assertSame($codeProvedAt, $this->verify($this->exchange($code)->json('id_token'))['auth_time']);
    }

    public function test_prompt_none_with_a_stale_session_returns_login_required()
    {
        $query = $this->redirectQuery($this->signedIn()->freshAt(now()->subMinutes(10))->get($this->authorizeUrl(['max_age' => '300', 'prompt' => 'none'])));

        $this->assertSame('login_required', $query['error']);
    }

    public function test_prompt_login_asks_again_even_right_after_signing_in()
    {
        $url = $this->authorizeUrl(['prompt' => 'login']);

        $this->signedIn()->freshAt(now()->subSeconds(5))->get($url)->assertRedirect(route('keyring.confirm.challenge'));
        $this->travel(2)->seconds();
        $this->confirm();
        $this->travel(1)->seconds();

        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($url)));
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_max_age_0_asks_again_then_lets_the_request_through()
    {
        $url = $this->authorizeUrl(['max_age' => '0']);

        $this->signedIn()->freshAt(now()->subSeconds(5))->get($url)->assertRedirect(route('keyring.confirm.challenge'));
        $this->travel(2)->seconds();
        $this->confirm();
        $this->travel(1)->seconds();

        $code = $this->redirectQuery($this->get($url))['code'];
        $this->assertEqualsWithDelta(now()->getTimestamp() - 1, $this->verify($this->exchange($code)->json('id_token'))['auth_time'], 1);
    }

    public function test_prompt_login_from_a_signed_out_browser_counts_that_sign_in()
    {
        $url = $this->authorizeUrl(['prompt' => 'login']);

        $this->get($url)->assertRedirect(route('login'));
        $this->travel(1)->seconds();
        $this->actingAs($this->user)->verifiedWith($this->totp)->freshAt(now());
        $this->travel(1)->seconds();

        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($url)));
    }

    public function test_prompt_none_never_shows_the_password_change_page()
    {
        Keyring::requirePasswordChange($this->user, 'Asked for by a test.');

        $query = $this->redirectQuery($this->signedIn()->get($this->authorizeUrl(['prompt' => 'none'])));

        $this->assertSame('interaction_required', $query['error']);
        $this->assertSame('the-state', $query['state']);
        $this->get($this->authorizeUrl())->assertRedirect('/settings/security');
    }

    public function test_prompt_none_never_shows_the_add_a_second_factor_page()
    {
        $passwordOnly = User::factory()->create();

        $query = $this->redirectQuery($this->actingAs($passwordOnly)->withAssurance(Assurance::AAL1)->get($this->authorizeUrl(['prompt' => 'none'])));

        $this->assertSame('interaction_required', $query['error']);
    }

    public function test_prompt_and_acr_values_have_to_be_given_once_as_text()
    {
        foreach (['prompt' => 'none', 'acr_values' => 'aal1'] as $parameter => $value) {
            $this->app['auth']->forgetGuards();
            $this->flushSession();
            $this->assertSame('invalid_request', $this->redirectQuery($this->get($this->authorizeUrl([$parameter => [$value]])))['error'], "{$parameter}[] as a guest");
            $this->assertSame('invalid_request', $this->redirectQuery($this->signedIn()->get($this->authorizeUrl([$parameter => [$value]])))['error'], "{$parameter}[] signed in");
        }

        // Keyring asks for the password change before the request is read:
        // a prompt that isn't text is no prompt=none, so the page is shown.
        Keyring::requirePasswordChange($this->user, 'Asked for by a test.');
        $this->signedIn()->get($this->authorizeUrl(['prompt' => ['none']]))->assertRedirect('/settings/security');
    }

    public function test_max_age_has_to_be_a_number()
    {
        $this->assertSame('invalid_request', $this->redirectQuery($this->signedIn()->get($this->authorizeUrl(['max_age' => '5m'])))['error']);
    }

    /**
     * Answer Keyring's challenge. A fresh verification has to meet the
     * sign-in policy (two factors), so it's the app's code and the password.
     */
    private function confirm()
    {
        $this->post(route('keyring.confirm.verify', 'totp'), ['code' => $this->totpCode($this->totp)])
            ->assertRedirect(route('keyring.confirm.challenge'));

        return $this->post(route('keyring.confirm.verify', 'password'), ['password' => 'password']);
    }
}
