<?php

namespace Tests\Feature\Oidc;

use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Consent\Consents;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;

/**
 * The "Your agents" page (Lanyard's YourAgents): what acts for this account,
 * with what each may do in the consent page's words, and its revoke button,
 * which counts only with this session's CSRF token and comes back here.
 * Every case of the list and of revoking is in lanyard/lanyard's
 * YourAgentsTest.
 */
class YourAgentsTest extends OidcTestCase
{
    private const string RESOURCE = 'https://wiki.test/mcp';

    private Client $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-23 09:00:00'));
        app(Resources::class)->set($this->makeClient('Wiki', 'https://wiki.test'), [self::RESOURCE]);
        $this->agent = $this->makeClient('Agent', 'https://agent.test');
        app(Clients::class)->setFirstParty($this->agent, false);
        app(Consents::class)->remember((string) $this->user->id, $this->agent, self::RESOURCE, ['mcp:use']);
        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00'));
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('agents'))->assertRedirect(route('login'));
    }

    public function test_the_page_lists_each_agent_with_its_apps_what_it_may_do_and_when(): void
    {
        (new AccessToken)->forceFill([
            'id' => bin2hex(random_bytes(40)),
            'user_id' => (string) $this->user->id,
            'client_id' => $this->agent->id,
            'scopes' => ['openid', 'mcp:use'],
            'revoked' => false,
            'expires_at' => now()->addHour(),
            'resource' => self::RESOURCE,
            'created_at' => now()->subMinutes(5),
        ])->save();

        $this->signedIn()->get(route('agents'))->assertInertia(fn (Assert $page) => $page
            ->component('agents')
            ->where('agents', [[
                'clientId' => $this->agent->id,
                'name' => 'Agent',
                'host' => null,
                'apps' => ['Wiki'],
                'scopes' => ['Let an AI agent use an app for you', 'Sign you in'],
                'consentedAt' => '2026-11-23T09:00:00+00:00',
                'lastUsedAt' => '2026-11-23T09:55:00+00:00',
            ]]));
    }

    public function test_revoking_counts_only_with_this_sessions_token_and_comes_back_here(): void
    {
        $this->signedIn()->get(route('agents'))->assertOk();
        $this->checkingCsrfTokens();

        $this->post(route('lanyard.agents.revoke'), ['client_id' => $this->agent->id])->assertStatus(419);
        $this->post(route('lanyard.agents.revoke'), ['_token' => 'not-this-sessions', 'client_id' => $this->agent->id])->assertStatus(419);
        $this->assertSame(['mcp:use'], app(Consents::class)->remembered((string) $this->user->id, $this->agent, self::RESOURCE));

        $this->post(route('lanyard.agents.revoke'), ['_token' => session()->token(), 'client_id' => $this->agent->id])
            ->assertStatus(303)
            ->assertRedirect(route('agents'));

        $this->get(route('agents'))->assertInertia(fn (Assert $page) => $page->where('agents', []));
    }
}
