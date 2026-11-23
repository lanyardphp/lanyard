<?php

namespace Tests\Feature\Oidc;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Lanyard\Models\SigningKey;
use Lanyard\Security\Secrets;
use Lanyard\Signing\SigningKeys;
use Lanyard\Signing\SigningKeyState;
use Laravel\Passport\Passport;

/**
 * Lanyard's own signing keys: current signs, next waits in the JWKS, retired
 * ones stay published for as long as anything they signed may come back.
 * Passport's oauth-*.key files are never read or written.
 */
class SigningKeysTest extends OidcTestCase
{
    public function test_the_first_rotation_makes_a_current_and_a_next_key()
    {
        SigningKey::query()->delete();

        $this->artisan('lanyard:keys:rotate')->assertSuccessful();

        $this->assertEqualsCanonicalizing([SigningKeyState::Current, SigningKeyState::Next], SigningKey::all()->pluck('state')->all());
    }

    public function test_rotating_promotes_next_retires_current_and_makes_a_new_next()
    {
        $current = $this->kid(SigningKeyState::Current);
        $next = $this->kid(SigningKeyState::Next);

        $this->artisan('lanyard:keys:rotate')->assertSuccessful();

        $this->assertSame($next, $this->kid(SigningKeyState::Current));
        $this->assertSame(SigningKeyState::Retired, SigningKey::query()->findOrFail($current)->state);
        $this->assertEqualsWithDelta(time(), SigningKey::query()->findOrFail($current)->retired_at?->getTimestamp(), 5);
        $this->assertNotContains($this->kid(SigningKeyState::Next), [$current, $next]);
        $this->assertSame(3, SigningKey::query()->count());
    }

    public function test_there_is_never_more_than_one_current_and_one_next_key()
    {
        // Two rotations at once (two schedulers, a revocation during the
        // monthly run) would otherwise leave two current keys on PostgreSQL.
        foreach ([SigningKeyState::Current, SigningKeyState::Next] as $state) {
            // In a transaction of its own, which PostgreSQL won't carry on with after the violation.
            $this->assertThrows(fn () => DB::transaction(fn () => SigningKey::generate(app(Secrets::class))->forceFill(['state' => $state])->save()), UniqueConstraintViolationException::class);
        }

        SigningKey::generate(app(Secrets::class))->forceFill(['state' => SigningKeyState::Retired, 'retired_at' => now()])->save();
        SigningKey::generate(app(Secrets::class))->forceFill(['state' => SigningKeyState::Retired, 'retired_at' => now()])->save();
        $this->artisan('lanyard:keys:rotate')->assertSuccessful();
        $this->assertSame(5, SigningKey::query()->count());
    }

    public function test_a_retired_key_is_kept_for_the_configured_retention()
    {
        config(['lanyard.signing_keys.retired_retention_hours' => 24 * 7]);
        $retired = $this->kid(SigningKeyState::Current);
        $this->artisan('lanyard:keys:rotate');

        $this->travel(6)->days();
        $this->artisan('lanyard:keys:rotate');
        $this->assertTrue(SigningKey::query()->whereKey($retired)->exists(), 'Dropped before the retention was over');

        $this->travel(2)->days();
        $this->artisan('lanyard:keys:rotate');
        $this->assertFalse(SigningKey::query()->whereKey($retired)->exists(), 'Kept after the retention was over');
    }

    public function test_a_shorter_retention_is_raised_to_the_longest_delivery_window_plus_a_day()
    {
        config(['lanyard.signing_keys.retired_retention_hours' => 1]);
        $retired = $this->kid(SigningKeyState::Current);
        $this->artisan('lanyard:keys:rotate');

        $this->travel(26)->hours();
        $this->artisan('lanyard:keys:rotate');
        $this->assertTrue(SigningKey::query()->whereKey($retired)->exists(), 'Dropped while a security event token it signed may still be retried');

        $this->travel(2)->hours();
        $this->artisan('lanyard:keys:rotate');
        $this->assertFalse(SigningKey::query()->whereKey($retired)->exists());
    }

    public function test_the_keys_rotate_monthly_on_one_server()
    {
        $rotation = collect(app(Schedule::class)->events())->first(fn (Event $event) => str_contains((string) $event->command, 'lanyard:keys:rotate'));

        $this->assertNotNull($rotation, 'lanyard:keys:rotate isn\'t scheduled');
        $this->assertSame('0 0 1 * *', $rotation->expression);
        $this->assertTrue($rotation->onOneServer);
    }

    public function test_the_jwks_publishes_current_next_and_retired_keys_by_their_thumbprint()
    {
        $this->artisan('lanyard:keys:rotate');

        $keys = $this->getJson('/oauth/jwks')->assertOk()->json('keys');

        $this->assertSame(
            [$this->kid(SigningKeyState::Current), $this->kid(SigningKeyState::Next), $this->kid(SigningKeyState::Retired)],
            array_column($keys, 'kid'),
        );

        foreach ($keys as $jwk) {
            $this->assertSame(['kty', 'use', 'alg', 'kid', 'n', 'e'], array_keys($jwk), 'Only public parts');
            $this->assertSame(['RSA', 'sig', 'RS256'], [$jwk['kty'], $jwk['use'], $jwk['alg']]);
            $this->assertSame(self::thumbprint($jwk), $jwk['kid'], 'The kid is the RFC 7638 thumbprint');
        }
    }

    public function test_new_id_and_logout_tokens_carry_the_kid_of_the_key_that_just_became_current()
    {
        Http::fake();
        $next = $this->kid(SigningKeyState::Next);

        $this->artisan('lanyard:keys:rotate');
        $idToken = $this->signedIn()->exchange($this->codeFor())->json('id_token');
        $this->post(route('logout'));

        $this->assertSame($next, self::header($idToken)['kid']);
        $this->verify($idToken);
        Http::assertSent(fn (HttpRequest $request) => self::header($request['logout_token'])['kid'] === $next);
    }

    public function test_a_hint_signed_by_a_key_that_has_since_retired_is_accepted()
    {
        Http::fake();
        $hint = $this->signedIn()->exchange($this->codeFor())->json('id_token');

        $this->artisan('lanyard:keys:rotate');

        $this->assertSame(SigningKeyState::Retired, SigningKey::query()->findOrFail(self::header($hint)['kid'])->state);
        $this->get('/oauth/logout?'.http_build_query(['id_token_hint' => $hint, 'post_logout_redirect_uri' => 'http://a.test/']))
            ->assertRedirect('http://a.test/');
        $this->assertGuest();
    }

    public function test_a_hint_signed_by_a_key_that_is_not_published_is_not_used()
    {
        $claims = $this->verify($this->signedIn()->exchange($this->codeFor())->json('id_token'));
        $stranger = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($stranger, $strangerPem);

        foreach (['an-unknown-kid', $this->kid(SigningKeyState::Current)] as $kid) {
            $this->get('/oauth/logout?'.http_build_query([
                'id_token_hint' => JWT::encode($claims, $strangerPem, 'RS256', $kid),
                'post_logout_redirect_uri' => 'http://a.test/',
            ]))->assertOk()->assertViewIs('oidc.logout');
        }

        $this->assertAuthenticatedAs($this->user);
    }

    public function test_after_the_current_key_is_revoked_an_apps_logout_still_signs_out_of_the_idp()
    {
        Http::fake();
        $idToken = $this->signedIn()->exchange($this->codeFor())->json('id_token');
        app(SigningKeys::class)->revoke($this->kid(SigningKeyState::Current));
        $parameters = ['id_token_hint' => $idToken, 'client_id' => $this->client->id, 'post_logout_redirect_uri' => 'http://a.test/'];

        $this->get('/oauth/logout?'.http_build_query($parameters))->assertOk()->assertViewIs('oidc.logout');
        $this->post(route('lanyard.logout.confirm'), [...$parameters, '_token' => session()->token()])->assertRedirect('/');

        $this->assertGuest();
        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'http://a.test/backchannel');
    }

    public function test_revoking_the_current_key_drops_it_at_once_and_the_next_one_signs_from_then_on()
    {
        Http::fake();
        $revoked = $this->kid(SigningKeyState::Current);
        $next = $this->kid(SigningKeyState::Next);
        $hint = $this->signedIn()->exchange($this->codeFor())->json('id_token');

        $this->artisan('lanyard:keys:revoke', ['kid' => $revoked])->assertSuccessful();

        $this->assertNotContains($revoked, array_column($this->getJson('/oauth/jwks')->json('keys'), 'kid'));
        $this->assertSame($next, $this->kid(SigningKeyState::Current));
        $this->assertNotContains($this->kid(SigningKeyState::Next), [$revoked, $next]);
        $this->assertSame(2, SigningKey::query()->count());

        $idToken = $this->signedIn()->exchange($this->codeFor())->json('id_token');
        $this->post(route('logout'));
        $this->assertSame($next, self::header($idToken)['kid']);
        Http::assertSent(fn (HttpRequest $request) => self::header($request['logout_token'])['kid'] === $next);

        $this->assertHintNotAccepted($hint);
    }

    public function test_revoking_the_next_key_puts_a_new_one_in_its_place()
    {
        $current = $this->kid(SigningKeyState::Current);
        $revoked = $this->kid(SigningKeyState::Next);

        $this->artisan('lanyard:keys:revoke', ['kid' => $revoked])->assertSuccessful();

        $this->assertSame($current, $this->kid(SigningKeyState::Current));
        $this->assertNotSame($revoked, $this->kid(SigningKeyState::Next));
        $this->assertFalse(SigningKey::query()->whereKey($revoked)->exists());
        $this->assertNotContains($revoked, array_column($this->getJson('/oauth/jwks')->json('keys'), 'kid'));
    }

    public function test_revoking_a_retired_key_drops_it_and_leaves_the_others_alone()
    {
        Http::fake();
        $hint = $this->signedIn()->exchange($this->codeFor())->json('id_token');
        $revoked = self::header($hint)['kid'];
        $this->artisan('lanyard:keys:rotate');
        $current = $this->kid(SigningKeyState::Current);
        $next = $this->kid(SigningKeyState::Next);

        $this->artisan('lanyard:keys:revoke', ['kid' => $revoked])->assertSuccessful();

        $this->assertSame([$current, $next], array_column($this->getJson('/oauth/jwks')->json('keys'), 'kid'));
        $this->assertHintNotAccepted($hint);
    }

    public function test_revoking_a_kid_that_isnt_published_changes_nothing()
    {
        $before = SigningKey::query()->pluck('state', 'kid')->all();

        $this->artisan('lanyard:keys:revoke', ['kid' => 'no-such-kid'])
            ->expectsOutputToContain('No signing key has kid no-such-kid')
            ->assertFailed();

        $this->assertSame($before, SigningKey::query()->pluck('state', 'kid')->all());
    }

    public function test_signing_in_works_without_passports_key_files_and_never_writes_them()
    {
        $folder = $this->passportKeyFolder();

        $tokens = $this->signedIn()->exchange($this->codeFor())->assertOk()->json();
        $this->verify($tokens['id_token']);
        $this->app['auth']->forgetGuards();
        $this->withToken($tokens['access_token'])->getJson('/oauth/userinfo')->assertOk();
        $this->artisan('lanyard:keys:rotate')->assertSuccessful();

        $this->assertSame([], File::files($folder));
    }

    public function test_a_host_apps_passport_keys_are_left_alone_and_never_sign_anything()
    {
        $folder = $this->passportKeyFolder();
        $pair = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($pair, $privatePem);
        $publicPem = openssl_pkey_get_details($pair)['key'];
        File::put("{$folder}/oauth-private.key", $privatePem);
        File::put("{$folder}/oauth-public.key", $publicPem);
        $before = [File::hash("{$folder}/oauth-private.key"), File::hash("{$folder}/oauth-public.key")];

        $idToken = $this->signedIn()->exchange($this->codeFor())->assertOk()->json('id_token');
        $this->artisan('lanyard:keys:rotate')->assertSuccessful();

        $this->assertSame($before, [File::hash("{$folder}/oauth-private.key"), File::hash("{$folder}/oauth-public.key")]);
        $this->assertThrows(fn () => JWT::decode($idToken, new Key($publicPem, 'RS256')), SignatureInvalidException::class);
    }

    /** Refused as an id_token_hint at the authorization endpoint; not used at the logout endpoint, which asks instead. */
    private function assertHintNotAccepted(string $hint): void
    {
        $this->signedIn();

        $this->assertSame('invalid_request', $this->redirectQuery($this->get($this->authorizeUrl(['id_token_hint' => $hint])))['error']);
        $this->get('/oauth/logout?'.http_build_query(['id_token_hint' => $hint, 'post_logout_redirect_uri' => 'http://a.test/']))
            ->assertOk()->assertViewIs('oidc.logout');
        $this->assertAuthenticatedAs($this->user);
    }

    private function kid(SigningKeyState $state): string
    {
        return SigningKey::query()->where('state', $state)->sole()->kid;
    }

    /** Points Passport at a folder of its own for this test, with no PASSPORT_*_KEY settings. */
    private function passportKeyFolder(): string
    {
        $folder = storage_path('framework/testing/passport-'.Str::random(8));
        File::ensureDirectoryExists($folder);
        $previous = Passport::$keyPath;
        Passport::loadKeysFrom($folder);
        config(['passport.private_key' => null, 'passport.public_key' => null]);

        $this->beforeApplicationDestroyed(function () use ($folder, $previous) {
            Passport::$keyPath = $previous;
            File::deleteDirectory($folder);
        });

        return $folder;
    }

    /** @return array<string, mixed> */
    private static function header(string $jwt): array
    {
        return json_decode(JWT::urlsafeB64Decode(explode('.', $jwt)[0]), true);
    }

    /** @param  array<string, string>  $jwk */
    private static function thumbprint(array $jwk): string
    {
        return JWT::urlsafeB64Encode(hash('sha256', json_encode(['e' => $jwk['e'], 'kty' => $jwk['kty'], 'n' => $jwk['n']]), true));
    }
}
