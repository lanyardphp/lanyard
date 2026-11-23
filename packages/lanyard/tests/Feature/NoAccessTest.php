<?php

namespace Lanyard\Tests\Feature;

use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;

/**
 * Where the access check sits in an authorize request: after the identity
 * checks, before any step-up, and with its page found when a host's config
 * names none. The shared suite (ProtocolConformance) has the rest.
 */
final class NoAccessTest extends TestCase
{
    use SignsIn;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = $this->registerApp('app');
        app(Assignments::class)->setAccess($this->client, ClientAccess::Assigned, null);
        $this->host()->signIn(User::fixture());
    }

    /** A host that published its config before the page existed: its views array replaces the package's whole. */
    public function test_a_host_whose_views_name_no_page_for_it_gets_lanyards(): void
    {
        config(['lanyard.views' => ['logout' => 'lanyard::logout', 'error' => 'lanyard::error']]);

        $this->get($this->authorizeUrl())
            ->assertForbidden()
            ->assertViewIs('lanyard::no-access')
            ->assertSeeText('You can’t use app')
            ->assertSeeText('Back to app');
    }

    public function test_asking_for_a_level_above_the_session_shows_the_page_before_any_step_up(): void
    {
        $this->get($this->authorizeUrl(['acr_values' => 'high']))->assertForbidden()->assertViewIs('lanyard::no-access');

        $this->assertNull(session('url.intended'), 'Nothing was readied to come back to from a step-up.');
        $this->assertSame(0, AuthCode::query()->count());
    }

    /** OIDC Core 5.5.1: a claims request for another subject fails as a sign in, whatever the signed-in person may use. */
    public function test_a_request_for_someone_else_gets_login_required_before_access_is_asked(): void
    {
        $claims = json_encode(['id_token' => ['sub' => ['value' => 'someone-else']]], JSON_THROW_ON_ERROR);

        $this->get($this->authorizeUrl(['claims' => $claims]))
            ->assertRedirectContains('https://app.example/callback?')
            ->assertRedirectContains('error=login_required');
    }

    /** @param  array<string, string>  $parameters */
    private function authorizeUrl(array $parameters = []): string
    {
        return route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $this->client->id,
            'redirect_uri' => $this->client->redirect_uris[0],
            'scope' => 'openid',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ]);
    }
}
