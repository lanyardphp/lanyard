<?php

namespace Tests\Feature\Oidc;

use Inertia\Testing\AssertableInertia as Assert;
use Lanyard\Access\ClientAccess;
use Lanyard\Models\Client;

/**
 * The sign-in page, its second step and the confirm page name the app the
 * person is there for: an app an operator registered by its name, one
 * known by its metadata document by that document's host (its name is its
 * own say), as the consent page does. Reached from anywhere else, they name
 * none.
 */
class SignInPagesTest extends OidcTestCase
{
    public function test_signing_in_for_an_app_names_it_on_both_steps()
    {
        $this->get($this->authorizeUrl())->assertRedirect(route('login'));
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->component('auth/login')->where('app', 'App A'));

        $this->post(route('login'), ['email' => 'alice@example.test', 'password' => 'password'])->assertRedirect(route('keyring.login.challenge'));
        $this->get(route('keyring.login.challenge'))->assertInertia(fn (Assert $page) => $page->component('auth/challenge')->where('purpose', 'login')->where('app', 'App A'));
    }

    public function test_signing_in_from_anywhere_else_names_no_app()
    {
        $this->get('/dashboard')->assertRedirect(route('login'));
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->component('auth/login')->where('app', null));
    }

    public function test_an_agent_known_by_its_metadata_document_is_named_by_its_host()
    {
        $agent = Client::query()->forceCreate([
            'id' => 'https://agent.example/oauth/client.json',
            'name' => 'Your Bank',
            'secret' => null,
            'redirect_uris' => ['https://agent.example/callback'],
            'post_logout_redirect_uris' => [],
            'grant_types' => ['authorization_code'],
            'scopes' => ['openid'],
            'access' => ClientAccess::Everyone,
        ]);
        $intended = route('lanyard.authorize').'?'.http_build_query(['client_id' => $agent->id]);

        $this->withSession(['url.intended' => $intended])->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page->where('app', 'agent.example'));
    }

    public function test_a_recent_check_for_an_app_names_it()
    {
        $this->signedIn()->freshAt(now()->subMinutes(10))
            ->get($this->authorizeUrl(['max_age' => '60']))
            ->assertRedirect(route('keyring.confirm.challenge'));

        $this->get(route('keyring.confirm.challenge'))->assertInertia(fn (Assert $page) => $page->component('auth/challenge')->where('purpose', 'confirm')->where('app', 'App A'));
    }

    public function test_confirming_for_the_security_page_names_no_app()
    {
        $this->signedIn()->freshAt(now()->subHour())->get(route('security.edit'))->assertRedirect(route('keyring.confirm.challenge'));

        $this->get(route('keyring.confirm.challenge'))->assertInertia(fn (Assert $page) => $page->component('auth/challenge')->where('purpose', 'confirm')->where('app', null));
    }
}
