<?php

namespace Tests\Feature\Oidc;

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Keyring\Models\Authenticator;

/**
 * id_token_hint and login_hint on the authorize request (OIDC Core
 * 3.1.2.1). A request whose id_token_hint names someone is only answered
 * for them: "If the End-User identified by the ID Token is already logged in
 * or is logged in as a result of the request [...] the Authorization Server
 * returns a positive response; otherwise, it MUST return an error, such as
 * login_required". A login_hint fills in the login form, and a silent
 * request whose login_hint names someone else gets the same error.
 */
class HintsTest extends OidcTestCase
{
    private User $bob;

    private Authenticator $bobsTotp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bob = User::factory()->create(['email' => 'bob@example.test']);
        $this->bobsTotp = Authenticator::factory()->totp()->default()->for($this->bob, 'authenticatable')->create();
    }

    public function test_an_id_token_hint_for_the_person_signed_in_gets_a_code_even_once_it_expired()
    {
        $hint = $this->signedIn()->exchange($this->codeFor())->json('id_token');
        $this->travel(10)->minutes();

        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($this->authorizeUrl(['prompt' => 'none', 'id_token_hint' => $hint]))));
        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($this->authorizeUrl(['id_token_hint' => $hint]))));
    }

    public function test_an_id_token_hint_for_someone_else_gets_login_required_whatever_the_prompt()
    {
        $bobsHint = $this->signedIn($this->bob, $this->bobsTotp)->exchange($this->codeFor())->json('id_token');

        $this->signedIn();

        foreach (['none', null, 'login'] as $prompt) {
            $query = $this->redirectQuery($this->get($this->authorizeUrl(['prompt' => $prompt, 'id_token_hint' => $bobsHint])));

            $this->assertSame('login_required', $query['error'], "prompt={$prompt}");
            $this->assertSame('the-state', $query['state']);
        }
    }

    public function test_a_guest_with_an_id_token_hint_signs_in_and_only_the_hinted_person_gets_a_code()
    {
        $hint = $this->signedIn()->exchange($this->codeFor())->json('id_token');
        $url = $this->authorizeUrl(['id_token_hint' => $hint]);

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get($url)->assertRedirect(route('login'));

        $this->assertSame('login_required', $this->redirectQuery($this->signedIn($this->bob, $this->bobsTotp)->get($url))['error']);
        $this->assertArrayHasKey('code', $this->redirectQuery($this->signedIn()->get($url)));
    }

    public function test_an_id_token_hint_this_provider_did_not_issue_to_this_client_is_refused()
    {
        $other = $this->makeClient('App B', 'http://b.test');
        $hint = $this->signedIn()->exchange($this->codeFor())->json('id_token');
        $forOther = $this->exchange($this->codeFor($other), $other)->json('id_token');

        foreach (['forged' => substr($hint, 0, -10).'AAAAAAAAAA', 'issued to App B' => $forOther, 'not a token' => 'nonsense'] as $what => $bad) {
            $query = $this->redirectQuery($this->get($this->authorizeUrl(['id_token_hint' => $bad])));

            $this->assertSame('invalid_request', $query['error'], $what);
        }
    }

    public function test_a_silent_request_whose_login_hint_names_someone_else_gets_login_required()
    {
        $this->signedIn();

        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($this->authorizeUrl(['prompt' => 'none', 'login_hint' => 'Alice@Example.test']))));
        $this->assertSame('login_required', $this->redirectQuery($this->get($this->authorizeUrl(['prompt' => 'none', 'login_hint' => 'bob@example.test'])))['error']);

        // Signing in isn't needed, so a login_hint has nothing to say here.
        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($this->authorizeUrl(['login_hint' => 'bob@example.test']))));
    }

    public function test_a_login_hint_fills_in_the_login_form()
    {
        $this->get($this->authorizeUrl(['login_hint' => 'alice@example.test']))->assertRedirect(route('login'));
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->component('auth/login')->where('email', 'alice@example.test'));

        $this->flushSession();
        $this->get($this->authorizeUrl())->assertRedirect(route('login'));
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('email', ''));

        $this->flushSession();
        $this->get('/dashboard?login_hint=alice@example.test')->assertRedirect(route('login'));
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('email', ''));
    }
}
