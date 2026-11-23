<?php

namespace Tests\Feature\Oidc;

use App\Models\User;
use Defuse\Crypto\Crypto;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Keyring\Contracts\SessionRegistry;
use Keyring\Facades\Keyring;
use Keyring\Sessions\Sessions;
use Lanyard\OAuth\Repositories\AuthCodeRepository;
use Lanyard\Security\Secrets;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * No token outlives what it came from: a code redeemed twice takes its
 * tokens with it, and no refresh token is issued that could outlive the
 * IdP session. Nor does a code give more than it was issued for.
 */
class SessionTokensTest extends OidcTestCase
{
    public function test_redeeming_a_code_again_revokes_the_tokens_it_gave()
    {
        $code = $this->signedIn()->codeFor();
        $accessToken = $this->exchange($code)->assertOk()->json('access_token');

        $this->exchange($code)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);

        $this->userinfo($accessToken)->assertUnauthorized();
    }

    public function test_a_code_redeemed_twice_at_once_leaves_neither_token_usable()
    {
        $accessToken = $this->signedIn()->exchange($this->codeFor())->assertOk()->json('access_token');
        $codeId = (string) DB::table('lanyard_auth_codes')->value('id');

        // A second redemption that got past the revoked check before the
        // first one revoked the code: it only learns when revoking it too.
        $this->assertThrows(fn () => app(AuthCodeRepository::class)->revokeAuthCode($codeId),
            fn (OAuthServerException $exception) => $exception->getErrorType() === 'invalid_grant');

        $this->userinfo($accessToken)->assertUnauthorized();
    }

    public function test_a_code_is_encrypted_with_the_oidc_secret_never_app_key()
    {
        $code = $this->signedIn()->codeFor();
        $payload = app(Secrets::class)->decrypt(Secrets::AUTH_CODES, $code);

        $this->assertThrows(fn () => Crypto::decryptWithPassword($code, app('encrypter')->getKey()));
        $this->exchange(Crypto::encryptWithPassword($payload, app('encrypter')->getKey()))
            ->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
    }

    public function test_a_code_redeems_nothing_but_what_it_was_stored_for()
    {
        $someoneElse = User::factory()->create();
        $appB = $this->makeClient('App B', 'http://b.test');

        // What a payload changed by someone holding the key would ask for.
        $changes = [
            'another user' => [['user_id' => (string) $someoneElse->id], null],
            'another client' => [['client_id' => $appB->id], $appB],
            'more scopes' => [['scopes' => ['openid', 'email']], null],
        ];

        foreach ($changes as $change => [$fields, $client]) {
            $code = $this->signedIn()->codeFor(overrides: ['scope' => 'openid']);
            $payload = [...json_decode(app(Secrets::class)->decrypt(Secrets::AUTH_CODES, $code), true), ...$fields];

            $this->exchange(app(Secrets::class)->encrypt(Secrets::AUTH_CODES, json_encode($payload)), $client, ['redirect_uri' => $this->client->redirect_uris[0]])
                ->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
            $this->assertSame(0, DB::table('lanyard_access_tokens')->where('revoked', false)->count(), $change);
        }

        $this->assertFalse(DB::table('lanyard_grants')->where('user_id', $someoneElse->id)->exists());
    }

    public function test_an_expired_code_redeems_nothing_even_when_it_says_otherwise()
    {
        $code = $this->signedIn()->codeFor();
        DB::table('lanyard_auth_codes')->update(['expires_at' => now()->subSecond()]);
        $payload = [...json_decode(app(Secrets::class)->decrypt(Secrets::AUTH_CODES, $code), true), 'expire_time' => now()->addHour()->getTimestamp()];

        $this->exchange(app(Secrets::class)->encrypt(Secrets::AUTH_CODES, json_encode($payload)))->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->assertSame(0, DB::table('lanyard_access_tokens')->count());
    }

    public function test_a_refresh_token_is_issued_only_to_a_client_allowed_the_grant_and_dies_with_the_session()
    {
        Http::fake();
        $this->assertArrayNotHasKey('refresh_token', $this->signedIn()->exchange($this->codeFor())->assertOk()->json());
        $this->client->forceFill(['grant_types' => ['authorization_code', 'refresh_token']])->save();

        $tokens = $this->exchange($this->codeFor())->assertOk()->json();
        app(SessionRegistry::class)->revoke(session(Sessions::KEY));

        $this->assertArrayHasKey('refresh_token', $tokens);
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $this->client->id, 'client_secret' => self::SECRET])
            ->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->assertSame(0, DB::table('lanyard_refresh_tokens')->where('revoked', false)->count());
    }

    public function test_a_code_redeems_nothing_once_the_app_stopped_letting_its_user_in()
    {
        $code = $this->signedIn()->codeFor();
        Keyring::allowSignInWhen(fn () => false);

        $this->exchange($code)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);

        $this->assertSame(0, DB::table('lanyard_access_tokens')->where('revoked', false)->count());
    }

    public function test_a_session_that_ends_while_its_code_is_redeemed_gives_the_client_nothing()
    {
        Http::fake();
        $code = $this->signedIn()->codeFor();
        $registryId = session(Sessions::KEY);

        // Ended elsewhere just after this exchange stored the client's sid,
        // past the exchange's first look at the session.
        $ended = false;
        DB::listen(function (QueryExecuted $query) use (&$ended, $registryId) {
            if ($ended || ! preg_match('/^insert\b.*\blanyard_session_clients\b/is', $query->sql)) {
                return;
            }

            $ended = true;
            app(SessionRegistry::class)->revoke($registryId);
        });

        $this->exchange($code)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);

        $this->assertTrue($ended);
        $this->assertSame(0, DB::table('lanyard_access_tokens')->where('revoked', false)->count());
    }

    public function test_the_sid_stored_by_an_exchange_alongside_is_the_one_given()
    {
        $code = $this->signedIn()->codeFor();
        DB::table('lanyard_session_clients')->insert([
            'idp_session_id' => DB::table('lanyard_sessions')->value('id'),
            'client_id' => $this->client->id,
            'sid' => 'stored-by-the-exchange-alongside',
            'sub' => 'its-sub',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $idToken = $this->exchange($code)->assertOk()->json('id_token');

        $this->assertSame('stored-by-the-exchange-alongside', $this->verify($idToken)['sid']);
    }
}
