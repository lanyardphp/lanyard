<?php

namespace Lanyard\Tests\Feature;

use Lanyard\Models\AuthCode;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;

/**
 * A host's Inertia page (a login form) comes back to the authorize request
 * through redirect()->intended(), as an XHR that can't follow a redirect on
 * to the client's site: it gets Inertia's full page load of the same
 * authorize URL instead, and nothing is issued until that load.
 */
final class FullPageVisitTest extends TestCase
{
    use SignsIn;

    public function test_an_inertia_request_to_authorize_gets_a_full_page_load_of_it(): void
    {
        $client = $this->registerApp('app');
        $this->host()->signIn(User::fixture());
        $parameters = [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
        ];
        $url = route('lanyard.authorize', $parameters);

        $response = $this->get($url, ['X-Inertia' => 'true']);

        $response->assertStatus(409)->assertHeaderMissing('Location');
        $location = (string) $response->headers->get('X-Inertia-Location');
        $this->assertSame(route('lanyard.authorize'), strtok($location, '?'));
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertEquals($parameters, $query);
        $this->assertSame(0, AuthCode::query()->count());
        $this->get($url)->assertRedirectContains('https://app.example/callback?code=');
    }
}
