<?php

namespace Tests\Feature\Oidc;

use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Keyring\Enums\Assurance;
use Lanyard\Clients\Clients;

/**
 * What the authorization endpoint takes and what it sends back to the
 * client: POST as well as GET (OIDC Core 3.1.2.1), unknown scopes ignored,
 * and every answer to the redirect URI carrying iss (RFC 9207) and, on an
 * error, only the parameters OIDC Core 3.1.2.6 lists.
 */
class AuthorizationResponseTest extends OidcTestCase
{
    public function test_a_code_comes_back_with_the_issuer()
    {
        $query = $this->redirectQuery($this->signedIn()->get($this->authorizeUrl()));

        $this->assertEqualsCanonicalizing(['code', 'state', 'iss'], array_keys($query));
        $this->assertSame('https://idp.example', $query['iss']);
    }

    public function test_every_error_comes_back_with_the_issuer_the_state_and_nothing_else()
    {
        $passwordOnly = User::factory()->create();
        $thirdParty = $this->makeClient('App T', 'http://a.test');
        app(Clients::class)->setFirstParty($thirdParty, false);

        $errors = [
            'login_required' => fn () => $this->get($this->authorizeUrl(['prompt' => 'none'])),
            'invalid_scope' => fn () => $this->signedIn()->get($this->authorizeUrl(['scope' => 'email'])),
            'consent_required' => fn () => $this->signedIn()->get($this->authorizeUrl(['prompt' => 'none'], $thirdParty)),
            'interaction_required' => fn () => $this->actingAs($passwordOnly)->withAssurance(Assurance::AAL1)->get($this->authorizeUrl(['prompt' => 'none'])),
        ];

        foreach ($errors as $error => $request) {
            $this->app['auth']->forgetGuards();
            $this->flushSession();

            $query = $this->redirectQuery($request());

            $this->assertSame(['error' => $error, 'iss' => 'https://idp.example', 'state' => 'the-state'], Arr::except(Arr::sortRecursive($query), 'error_description'), $error);
            $this->assertNotEmpty($query['error_description'], $error);
        }
    }

    public function test_the_discovery_document_says_authorization_responses_carry_the_issuer()
    {
        $this->getJson('/.well-known/openid-configuration')->assertJson(['authorization_response_iss_parameter_supported' => true]);
    }

    public function test_unknown_scopes_are_ignored()
    {
        $this->signedIn()->exchange($this->codeFor(overrides: ['scope' => 'openid made-up profile also:unknown email']))->assertOk();

        $this->assertSame(['openid', 'profile', 'email'], json_decode((string) DB::table('lanyard_access_tokens')->value('scopes'), true));
    }

    public function test_a_request_left_without_openid_is_still_refused()
    {
        $query = $this->redirectQuery($this->signedIn()->get($this->authorizeUrl(['scope' => 'made-up profile'])));

        $this->assertSame('invalid_scope', $query['error']);
        $this->assertSame('the-state', $query['state']);
    }

    public function test_a_post_is_sent_on_as_the_same_request_by_get()
    {
        parse_str((string) parse_url($this->authorizeUrl(['prompt' => 'none']), PHP_URL_QUERY), $parameters);

        $response = $this->post('/oauth/authorize', $parameters)->assertStatus(303);

        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(route('lanyard.authorize'), strtok($location, '?'));
        $this->assertSame($parameters, $query);

        // A cross-site POST carries no SameSite=Lax cookie: a new session
        // cookie here would replace the browser's, signing it out.
        $response->assertCookieMissing((string) config('session.cookie'));
    }

    public function test_the_get_a_post_was_sent_on_as_gives_the_client_its_code()
    {
        parse_str((string) parse_url($this->authorizeUrl(), PHP_URL_QUERY), $parameters);

        $location = (string) $this->post('/oauth/authorize', $parameters)->headers->get('Location');

        $this->assertArrayHasKey('code', $this->redirectQuery($this->signedIn()->get($location)));
    }
}
