<?php

namespace Tests\Feature\Oidc;

use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Lanyard\Clients\Clients;

/**
 * Which claims a client gets, and where. With an access token, the claims
 * a scope asks for come from userinfo, not the ID token (OIDC Core 5.4);
 * the claims parameter asks for single claims in either place (5.5); and
 * userinfo takes its access token in a form body too (RFC 6750 2.2).
 */
class ClaimsTest extends OidcTestCase
{
    private const array PROFILE = [
        'given_name' => 'Alice',
        'family_name' => 'Example',
        'middle_name' => 'Jane',
        'nickname' => 'Al',
        'preferred_username' => 'alice',
        'profile' => 'https://alice.example/about',
        'picture' => 'https://alice.example/me.png',
        'website' => 'https://alice.example',
        'gender' => 'female',
        'birthdate' => '1990-04-01',
        'zoneinfo' => 'Europe/Amsterdam',
        'locale' => 'en-GB',
    ];

    public function test_the_claims_a_scope_asks_for_come_from_userinfo_not_the_id_token()
    {
        $tokens = $this->signedIn()->exchange($this->codeFor())->json();
        $claims = $this->verify($tokens['id_token']);

        foreach (['email', 'email_verified', 'name', 'updated_at'] as $claim) {
            $this->assertArrayNotHasKey($claim, $claims);
        }

        $this->userinfo($tokens['access_token'])->assertOk()->assertExactJson([
            'sub' => $this->storedSubject($this->client),
            'email' => 'alice@example.test',
            'email_verified' => true,
            'name' => 'Alice Example',
            'updated_at' => $this->user->fresh()?->updated_at?->getTimestamp(),
        ]);
    }

    public function test_profile_releases_every_profile_claim_the_person_has_and_leaves_out_the_rest()
    {
        $this->user->forceFill(['profile_claims' => self::PROFILE])->save();

        $this->userinfoFor(['scope' => 'openid profile'])->assertOk()->assertExactJson([
            'sub' => $this->storedSubject($this->client),
            ...self::PROFILE,
            'name' => 'Alice Example',
            'updated_at' => $this->user->fresh()?->updated_at?->getTimestamp(),
        ]);

        $this->user->forceFill(['profile_claims' => ['nickname' => 'Al', 'gender' => '', 'locale' => ['en'], 'password' => 'not a claim']])->save();

        $this->userinfoFor(['scope' => 'openid profile'])->assertExactJson([
            'sub' => $this->storedSubject($this->client),
            'name' => 'Alice Example',
            'nickname' => 'Al',
            'updated_at' => $this->user->fresh()?->updated_at?->getTimestamp(),
        ]);
    }

    public function test_the_claims_parameter_asks_for_single_claims_in_the_id_token_or_from_userinfo()
    {
        $tokens = $this->signedIn()->exchange($this->codeFor(overrides: [
            'scope' => 'openid',
            'claims' => json_encode(['userinfo' => ['name' => ['essential' => true]], 'id_token' => ['email' => null]]),
        ]))->json();

        $idToken = $this->verify($tokens['id_token']);
        $this->assertSame('alice@example.test', $idToken['email']);
        $this->assertArrayNotHasKey('email_verified', $idToken);
        $this->assertArrayNotHasKey('name', $idToken);

        $this->userinfo($tokens['access_token'])->assertExactJson(['sub' => $this->storedSubject($this->client), 'name' => 'Alice Example']);
    }

    public function test_a_claim_asked_for_by_name_only_goes_to_a_client_registered_for_its_scope()
    {
        $limited = $this->makeClient('Limited', 'http://limited.test', scopes: ['openid']);

        $tokens = $this->signedIn()->exchange($this->codeFor($limited, [
            'claims' => json_encode(['userinfo' => ['name' => null, 'email' => null], 'id_token' => ['email' => null]]),
        ]), $limited)->json();

        $this->assertArrayNotHasKey('email', $this->verify($tokens['id_token']));
        $this->userinfo($tokens['access_token'])->assertExactJson(['sub' => $this->storedSubject($limited)]);
    }

    public function test_a_claim_asked_for_with_a_value_is_only_released_with_that_value()
    {
        $claims = $this->userinfoFor(['scope' => 'openid', 'claims' => json_encode(['userinfo' => [
            'email' => ['value' => 'someone@else.test'],
            'name' => ['values' => ['Bob', 'Alice Example']],
        ]])])->json();

        $this->assertArrayNotHasKey('email', $claims);
        $this->assertSame('Alice Example', $claims['name']);
    }

    public function test_a_claims_request_for_another_subject_fails_the_request()
    {
        $this->signedIn();
        $sub = $this->verify($this->exchange($this->codeFor())->json('id_token'))['sub'];

        foreach (['id_token', 'userinfo'] as $member) {
            $query = $this->redirectQuery($this->get($this->authorizeUrl(['claims' => json_encode([$member => ['sub' => ['value' => 'someone-else']]])])));
            $this->assertSame('login_required', $query['error'], $member);
        }

        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($this->authorizeUrl(['claims' => json_encode(['id_token' => ['sub' => ['value' => $sub]]])]))));
    }

    public function test_an_essential_acr_comes_back_as_one_of_the_values_asked_for_or_the_request_fails()
    {
        $this->signedIn();
        $acr = fn (array $values) => $this->verify($this->exchange($this->codeFor(overrides: [
            'claims' => json_encode(['id_token' => ['acr' => ['essential' => true, 'values' => $values]]]),
        ]))->json('id_token'))['acr'];

        $this->assertSame('aal2', $acr(['aal2']));
        $this->assertSame('aal1', $acr(['aal1']), 'an aal2 session meets aal1, the value asked for');
        $this->assertSame('aal2', $acr(['urn:unknown', 'aal1', 'aal2']));

        // Out of an authenticator app's reach: Keyring's answer, as for acr_values=aal3.
        $this->get($this->authorizeUrl(['claims' => json_encode(['id_token' => ['acr' => ['essential' => true, 'values' => ['aal3']]]])]))
            ->assertRedirect('/settings/security');

        $query = $this->redirectQuery($this->get($this->authorizeUrl(['claims' => json_encode(['id_token' => ['acr' => ['essential' => true, 'value' => 'urn:unknown']]])])));
        $this->assertSame('access_denied', $query['error']);
    }

    public function test_a_claims_parameter_that_is_not_a_claims_request_is_refused()
    {
        $this->signedIn();

        foreach (['not json', '"a string"', '["a list"]', '{"userinfo": "name"}', '{"id_token": {"email": true}}', '{"userinfo": {"name": {"essential": "yes"}}}',
            '{"id_token": {"acr": {"essential": true, "values": [["aal1"]]}}}', '{"id_token": {"acr": {"essential": true, "value": {"level": 1}}}}'] as $claims) {
            $this->assertSame('invalid_request', $this->redirectQuery($this->get($this->authorizeUrl(['claims' => $claims])))['error'], $claims);
        }
    }

    public function test_the_discovery_document_lists_the_claims_and_the_claims_parameter()
    {
        $discovery = $this->getJson('/.well-known/openid-configuration')->json();

        $this->assertTrue($discovery['claims_parameter_supported']);
        $this->assertEmpty(array_diff([...array_keys(self::PROFILE), 'name', 'updated_at', 'email', 'email_verified'], $discovery['claims_supported']));
    }

    public function test_userinfo_takes_the_access_token_in_a_form_body()
    {
        $token = $this->signedIn()->exchange($this->codeFor())->json('access_token');

        $this->app['auth']->forgetGuards();
        $this->post('/oauth/userinfo', ['access_token' => $token])->assertOk()->assertJson(['sub' => $this->storedSubject($this->client)]);

        $this->app['auth']->forgetGuards();
        $this->postJson('/oauth/userinfo', ['access_token' => $token])->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->post('/oauth/userinfo', ['access_token' => $token])
            ->assertStatus(400)
            ->assertJson(['error' => 'invalid_request'])
            ->assertHeader('WWW-Authenticate', 'Bearer error="invalid_request", error_description="Send the access token one way only."');
    }

    /** A claim the app maps to the profile JSON (handoff 3, assumed choice 14): with profile from userinfo, and in the ID token when asked for there. */
    public function test_a_claim_the_app_maps_to_the_profile_goes_with_profile_and_in_the_id_token_when_asked_for()
    {
        $this->user->forceFill(['profile_claims' => [...self::PROFILE, 'department' => 'Engines']])->save();
        app(Clients::class)->mapClaims($this->client, ['department' => 'profile_claims.department'], null);

        $tokens = $this->signedIn()->exchange($this->codeFor(overrides: ['claims' => json_encode(['id_token' => ['department' => null]])]))->json();

        $this->assertSame('Engines', $this->verify($tokens['id_token'])['department']);
        $this->userinfo($tokens['access_token'])->assertJsonPath('department', 'Engines')->assertJsonPath('nickname', 'Al');
        $this->assertArrayNotHasKey('department', $this->userinfoFor(['scope' => 'openid email'])->json());
    }

    /**
     * Keyring's authenticators are a relation (HasKeyring), and their secret
     * is hidden and encrypted: a path through them is refused when it's set,
     * and a map stored without that check releases nothing from it.
     */
    public function test_an_authenticators_secret_is_never_a_claim()
    {
        $this->assertNotEmpty($this->user->authenticators()->sole()->secret);
        $refusals = [
            'authenticators.0.secret' => '"authenticators" is a relation of App\Models\User, and a path never goes through one',
            'password' => '"password" is never released',
            'remember_token' => '"remember_token" is never released',
        ];

        foreach ($refusals as $path => $why) {
            try {
                app(Clients::class)->mapClaims($this->client, ['totp' => $path], null);
                $this->fail("{$path} was mapped.");
            } catch (ValidationException $exception) {
                $this->assertSame(['claims' => ["The claim \"totp\" can't be mapped to \"{$path}\" (claims): {$why}."]], $exception->errors());
            }
        }

        $this->client->forceFill(['claim_map' => ['totp' => 'authenticators.0.secret', 'totps' => 'authenticators']])->save();
        $claims = $this->userinfoFor(['claims' => json_encode(['userinfo' => ['totp' => null, 'totps' => null]])])->assertOk()->json();

        $this->assertArrayNotHasKey('totp', $claims);
        $this->assertArrayNotHasKey('totps', $claims);
    }

    /** @param  array<string, string>  $overrides */
    private function userinfoFor(array $overrides): TestResponse
    {
        return $this->userinfo($this->signedIn()->exchange($this->codeFor(overrides: $overrides))->json('access_token'));
    }
}
