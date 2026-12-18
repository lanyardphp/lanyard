<?php

namespace Lanyard\Keyring\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Keyring\Changes\PasswordChanges;
use Keyring\Events\AuthenticatorAdded;
use Keyring\Events\AuthenticatorRemoved;
use Keyring\Events\PasswordRemoved;
use Keyring\Facades\Keyring;
use Keyring\Models\Authenticator;
use Lanyard\Keyring\Tests\Fixtures\UpdatePassword;
use Lanyard\Keyring\Tests\Fixtures\User;
use Lanyard\Keyring\Tests\SignsIn;
use Lanyard\Keyring\Tests\TestCase;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Subjects\Subjects;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Keyring's credential changes reach an app with a stream as CAEP
 * credential-change: a password changed or reset, an authenticator added or
 * removed, each in CAEP's words; a factor CAEP has no type for, nothing.
 */
final class CredentialChangesTest extends TestCase
{
    use SignsIn;

    private const string STREAM = 'https://streamed.example/ssf';

    /** @return array<string, array{callable(): Authenticator, ?string}> */
    public static function authenticators(): array
    {
        return [
            'an authenticator app' => [fn () => Authenticator::factory()->totp()->make(), 'app'],
            'a passkey built in' => [fn () => Authenticator::factory()->passkey()->make(['transports' => ['hybrid', 'internal']]), 'fido2-platform'],
            'a security key' => [fn () => Authenticator::factory()->securityKey()->make(), 'fido2-roaming'],
            'a key that named no transport' => [fn () => Authenticator::factory()->securityKey()->make(['transports' => null]), 'fido2-roaming'],
            'recovery codes' => [fn () => Authenticator::factory()->recoveryCodes()->make(), null],
            'an email code' => [fn () => Authenticator::factory()->emailCode()->make(), null],
        ];
    }

    public function test_a_password_changed_through_keyring_is_a_password_update(): void
    {
        Keyring::updateUserPasswordsUsing(UpdatePassword::class);
        $user = User::fixture();
        $this->streamedAppFor($user);

        $this->inABrowserOf($user)->verifiedWith($user->authenticators()->sole())->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'a-new-long-passphrase',
            'password_confirmation' => 'a-new-long-passphrase',
        ])->assertRedirect();

        $this->assertSame([['password', 'update']], $this->credentialChanges());
    }

    /** Since keyring 0.8.2 a reset takes off a key added within the week, which is a delete of its own. */
    public function test_a_password_reset_is_a_password_update_and_takes_off_a_key_added_this_week(): void
    {
        $user = User::fixture();
        $this->streamedAppFor($user);

        app(PasswordChanges::class)->reset($user, function () use ($user) {
            $user->forceFill(['password' => 'a-new-long-passphrase'])->save();
        });

        $this->assertSame([['fido2-roaming', 'delete'], ['password', 'update']], $this->credentialChanges());
    }

    public function test_a_password_reset_beside_a_key_older_than_a_week_is_only_a_password_update(): void
    {
        $this->travel(-8)->days();
        $user = User::fixture();
        $this->travelBack();
        $this->streamedAppFor($user);

        app(PasswordChanges::class)->reset($user, function () use ($user) {
            $user->forceFill(['password' => 'a-new-long-passphrase'])->save();
        });

        $this->assertSame([['password', 'update']], $this->credentialChanges());
    }

    /** By the person (DELETE /user/password) or by the app (forceRemove()): Keyring's PasswordRemoved either way. */
    public function test_a_password_removed_is_a_password_delete(): void
    {
        $user = User::fixture();
        $this->streamedAppFor($user);

        PasswordRemoved::dispatch($user);

        $this->assertSame([['password', 'delete']], $this->credentialChanges());
    }

    /** @param  callable(): Authenticator  $authenticator */
    #[DataProvider('authenticators')]
    public function test_an_authenticator_added_is_a_create_and_one_removed_a_delete(callable $authenticator, ?string $credentialType): void
    {
        $user = User::fixture();
        $this->streamedAppFor($user);

        AuthenticatorAdded::dispatch($user, $authenticator());
        AuthenticatorRemoved::dispatch($user, $authenticator());

        $this->assertSame($credentialType === null ? [] : [[$credentialType, 'create'], [$credentialType, 'delete']], $this->credentialChanges());
    }

    /** An app with a push stream that the person has signed in to. */
    private function streamedAppFor(User $user): void
    {
        $app = $this->registerApp('streamed');
        app(Streams::class)->setByOperator($app, Stream::PUSH, self::STREAM);
        app(Subjects::class)->grant($app, $user);
    }

    /** @return list<array{string, string}> each credential-change pushed to the app, as its credential and change types */
    private function credentialChanges(): array
    {
        return array_values(collect(Http::recorded())
            ->map(fn (array $exchange) => $exchange[0])
            ->filter(fn (Request $request) => $request->url() === self::STREAM)
            ->map(function (Request $request) {
                $token = (new Parser(new JoseEncoder))->parse($request->body() ?: $this->fail('An empty push.'));
                $this->assertInstanceOf(UnencryptedToken::class, $token);

                return $token->claims()->get('events')[Streams::CREDENTIAL_CHANGE] ?? null;
            })
            ->filter()
            ->map(fn (array $change) => [$change['credential_type'], $change['change_type']])
            ->all());
    }
}
