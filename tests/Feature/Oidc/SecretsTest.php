<?php

namespace Tests\Feature\Oidc;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Lanyard\Models\SigningKey;
use RuntimeException;

/**
 * Lanyard's own secret (LANYARD_SECRETS), not APP_KEY, with an ID so it can
 * rotate: a new secret goes in front, the earlier ones keep working until
 * they're removed.
 */
class SecretsTest extends OidcTestCase
{
    public function test_an_access_token_outlives_a_new_secret_in_front_but_not_the_removal_of_its_own()
    {
        $token = $this->signedIn()->exchange($this->codeFor())->json('access_token');
        $newSecret = self::secret('two');

        config(['lanyard.secrets' => $newSecret.','.config('lanyard.secrets')]);
        $tokenUnderTheNewSecret = $this->exchange($this->codeFor())->json('access_token');
        $this->userinfo($token)->assertOk();

        config(['lanyard.secrets' => $newSecret]);
        $this->userinfo($token)->assertUnauthorized();
        $this->userinfo($tokenUnderTheNewSecret)->assertOk();
    }

    public function test_back_channel_logout_still_finds_the_session_after_a_new_secret_goes_in_front()
    {
        Http::fake();
        $sid = $this->verify($this->signedIn()->exchange($this->codeFor())->json('id_token'))['sid'];

        config(['lanyard.secrets' => self::secret('two').','.config('lanyard.secrets')]);

        $this->assertSame($sid, $this->verify($this->exchange($this->codeFor())->json('id_token'))['sid'], 'A new sid in the same session');
        $this->assertSame(1, DB::table('lanyard_session_clients')->count());

        $this->post(route('logout'));

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request) => $this->verify($request['logout_token'])['sid'] === $sid);
    }

    public function test_rotating_app_key_leaves_access_tokens_alone()
    {
        $token = $this->signedIn()->exchange($this->codeFor())->json('access_token');

        $this->rotateAppKey();

        $this->userinfo($token)->assertOk();
    }

    public function test_rotating_app_key_leaves_back_channel_logout_alone()
    {
        Http::fake();
        $sid = $this->verify($this->signedIn()->exchange($this->codeFor())->json('id_token'))['sid'];

        $this->rotateAppKey();

        $this->post(route('logout'));
        Http::assertSent(fn (HttpRequest $request) => $this->verify($request['logout_token'])['sid'] === $sid);
    }

    public function test_signing_keys_are_stored_encrypted_and_follow_the_current_secret()
    {
        $stored = SigningKey::query()->pluck('private_key');
        $this->assertCount(2, $stored);
        $stored->each(fn (string $privateKey) => $this->assertStringNotContainsString('PRIVATE KEY', $privateKey));

        $newSecret = self::secret('two');
        config(['lanyard.secrets' => $newSecret.','.config('lanyard.secrets')]);
        $this->verify($this->signedIn()->exchange($this->codeFor())->json('id_token'));

        // Rotating the keys encrypts them all with the new secret, so the
        // earlier one can go. The next key it makes and the keys it encrypts
        // again are Lanyard's own writes; the ones above came from the test's
        // PremadeSigningKeys.
        $this->artisan('lanyard:keys:rotate')->assertSuccessful();
        SigningKey::query()->pluck('private_key')->each(fn (string $privateKey) => $this->assertStringNotContainsString('PRIVATE KEY', $privateKey));
        config(['lanyard.secrets' => $newSecret]);
        $this->verify($this->exchange($this->codeFor())->json('id_token'));
    }

    public function test_a_missing_short_or_malformed_secret_says_what_to_do()
    {
        $cases = [
            '' => 'Set LANYARD_SECRETS',
            'one:'.base64_encode(random_bytes(16)) => 'OIDC secret "one" is 16 bytes',
            base64_encode(random_bytes(32)) => 'isn\'t "id:base64-secret"',
            self::secret('one').','.self::secret('one') => 'names secret "one" twice',
        ];

        foreach ($cases as $secrets => $message) {
            config(['lanyard.secrets' => $secrets]);

            $this->assertThrows(fn () => Artisan::call('lanyard:keys:rotate'), RuntimeException::class, $message);
            $this->assertThrows(fn () => Artisan::call('lanyard:keys:rotate'), RuntimeException::class, 'openssl rand -base64 32');
        }
    }

    /** As Laravel rotates it: a new APP_KEY, the old one in APP_PREVIOUS_KEYS. */
    private function rotateAppKey(): void
    {
        config(['app.previous_keys' => [config('app.key')], 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    }

    /** A LANYARD_SECRETS entry: the ID, then 32 random bytes in base64. */
    private static function secret(string $id): string
    {
        return $id.':'.base64_encode(random_bytes(32));
    }
}
