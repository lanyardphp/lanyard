<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lanyard\Connect\SsoDomains;
use Lanyard\Connect\Tests\Fixtures\TwoFactorUser;
use Lanyard\Connect\Tests\TestCase;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\FortifyServiceProvider;
use Orchestra\Testbench\Attributes\DefineRoute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Threat (c) for resets and registration: no password can be set for an
 * email at an SSO domain (Company.com here). The connector refuses resets
 * in Laravel's password broker, both the link and a reset with a token
 * sent before the domain was configured, whichever host calls it (Fortify's
 * routes, or the Password facade as Breeze's do); registration is refused
 * by the host's action calling the connector's check, as the README has it.
 * In every spelling of the domain; another domain resets and registers.
 */
class ResetAndRegistrationTest extends TestCase
{
    private const string REFUSAL = 'company.com accounts sign in with single sign-on.';

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), FortifyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.providers.users.model', TwoFactorUser::class);
        $app['config']->set('fortify.views', false);
        $app['config']->set('fortify.features', [Features::resetPasswords(), Features::registration()]);
        $app['config']->set('lanyard-connect.domains', ['Company.com' => 'company']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The password broker's timebox pads every answer to 200ms of real time.
        Sleep::fake();
        Notification::fake();
        $this->wireFortifyAsAHostDoes();
    }

    /** @return array<string, array{string}> */
    public static function spellingsOfAnEmailAtTheSsoDomain(): array
    {
        return [
            'lower case' => ['bob@company.com'],
            'upper case' => ['BOB@COMPANY.COM'],
            'fullwidth' => ['bob@ｃｏｍｐａｎｙ．ｃｏｍ'],
        ];
    }

    /**
     * Each host's reset routes, by their prefix.
     *
     * @return array<string, array{string}>
     */
    public static function hosts(): array
    {
        return [
            'Fortify' => [''],
            'the Password facade, as Breeze' => ['/breeze'],
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function hostsAndSpellings(): array
    {
        $cases = [];

        foreach (self::hosts() as $host => [$prefix]) {
            foreach (self::spellingsOfAnEmailAtTheSsoDomain() as $spelling => [$email]) {
                $cases["{$host}, {$spelling}"] = [$prefix, $email];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('hostsAndSpellings')]
    #[DefineRoute('defineBreezeResetRoutes')]
    public function a_reset_link_is_refused_to_an_email_at_an_sso_domain(string $host, string $email): void
    {
        $this->user($email);

        $this->postJson("{$host}/forgot-password", ['email' => $email])
            ->assertJsonValidationErrors(['email' => self::REFUSAL]);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    /** The same answer whether or not anyone has the address, so it tells nothing about accounts. */
    #[Test]
    #[DataProvider('hosts')]
    #[DefineRoute('defineBreezeResetRoutes')]
    public function a_reset_link_is_refused_alike_to_an_address_at_an_sso_domain_that_nobody_has(string $host): void
    {
        $this->postJson("{$host}/forgot-password", ['email' => 'nobody@company.com'])
            ->assertJsonValidationErrors(['email' => self::REFUSAL]);

        $this->postJson("{$host}/reset-password", $this->reset('nobody@company.com', 'any-token'))
            ->assertJsonValidationErrors(['email' => self::REFUSAL]);
    }

    #[Test]
    #[DataProvider('hostsAndSpellings')]
    #[DefineRoute('defineBreezeResetRoutes')]
    public function a_reset_with_a_token_sent_before_the_domain_was_configured_is_refused(string $host, string $email): void
    {
        $bob = $this->user($email);
        config()->set('lanyard-connect.domains', []);
        $token = $this->resetLinkTokenFor($bob, $host);
        config()->set('lanyard-connect.domains', ['Company.com' => 'company']);

        $this->postJson("{$host}/reset-password", $this->reset($email, $token))
            ->assertJsonValidationErrors(['email' => self::REFUSAL]);

        $this->assertTrue(Hash::check('password', (string) $bob->fresh()?->password));
        $this->assertGuest();
    }

    /**
     * MySQL's usual collations compare without accents, so a lookup may find
     * bob@company.com for bob@cömpany.com, another domain: the user it finds
     * is refused by their stored email. The provider here folds accents as
     * those collations do, so every database shows it.
     */
    #[Test]
    public function a_reset_is_refused_by_the_stored_email_of_the_user_a_folded_lookup_finds(): void
    {
        Auth::provider('folding', fn ($app, array $config) => new class($app['hash'], $config['model']) extends EloquentUserProvider
        {
            /** @param  array<string, mixed>  $credentials */
            public function retrieveByCredentials(array $credentials)
            {
                return parent::retrieveByCredentials(array_map(fn ($value) => is_string($value) ? Str::ascii($value) : $value, $credentials));
            }
        });
        config()->set('auth.providers.users.driver', 'folding');
        $bob = $this->user('bob@company.com');
        $token = Password::createToken($bob);

        $this->postJson('/forgot-password', ['email' => 'bob@cömpany.com'])
            ->assertJsonValidationErrors(['email' => self::REFUSAL]);
        Notification::assertNothingSent();

        $this->postJson('/reset-password', $this->reset('bob@cömpany.com', $token))
            ->assertJsonValidationErrors(['email' => self::REFUSAL]);
        $this->assertTrue(Hash::check('password', (string) $bob->fresh()?->password));
    }

    #[Test]
    #[DataProvider('hosts')]
    #[DefineRoute('defineBreezeResetRoutes')]
    public function an_email_at_another_domain_resets_its_password(string $host): void
    {
        $alice = $this->user('alice@example.com');

        $token = $this->resetLinkTokenFor($alice, $host);
        $this->postJson("{$host}/reset-password", $this->reset('alice@example.com', $token))->assertOk();

        $this->assertTrue(Hash::check('a-new-password', (string) $alice->fresh()?->password));
    }

    #[Test]
    #[DataProvider('spellingsOfAnEmailAtTheSsoDomain')]
    public function registration_is_refused_to_an_email_at_an_sso_domain(string $email): void
    {
        $this->postJson('/register', ['email' => $email, 'password' => 'a-password', 'password_confirmation' => 'a-password'])
            ->assertJsonValidationErrors(['email' => self::REFUSAL]);

        $this->assertDatabaseCount('users', 0);
        $this->assertGuest();
    }

    #[Test]
    public function an_email_at_another_domain_registers(): void
    {
        $this->postJson('/register', ['email' => 'alice@example.com', 'password' => 'a-password', 'password_confirmation' => 'a-password'])
            ->assertCreated();

        $alice = TwoFactorUser::query()->where('email', 'alice@example.com')->sole();
        $this->assertAuthenticatedAs($alice);
    }

    /** A reset link asked for through the host's route, and the token it carries. */
    private function resetLinkTokenFor(TwoFactorUser $user, string $host): string
    {
        $this->postJson("{$host}/forgot-password", ['email' => $user->email])->assertOk();

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
            $token = $notification->token;

            return true;
        });

        return (string) $token;
    }

    /** @return array<string, string> */
    private function reset(string $email, string $token): array
    {
        return ['email' => $email, 'token' => $token, 'password' => 'a-new-password', 'password_confirmation' => 'a-new-password'];
    }

    /** A user of the app's own login. */
    private function user(string $email): TwoFactorUser
    {
        return TwoFactorUser::query()->create(['email' => $email, 'password' => Hash::make('password')]);
    }

    /**
     * Fortify's two actions, as its stubs have them: registration calls the
     * connector's check before it validates or creates anything (README);
     * a reset needs nothing, since the broker refuses first.
     */
    private function wireFortifyAsAHostDoes(): void
    {
        Fortify::createUsersUsing(fn () => new class implements CreatesNewUsers
        {
            /** @param  array<string, string>  $input */
            public function create(array $input): TwoFactorUser
            {
                app(SsoDomains::class)->assertMayUsePassword((string) ($input['email'] ?? ''));

                Validator::make($input, [
                    'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
                    'password' => ['required', 'string', 'confirmed'],
                ])->validate();

                return TwoFactorUser::query()->create(['email' => $input['email'], 'password' => Hash::make($input['password'])]);
            }
        });

        Fortify::resetUserPasswordsUsing(fn () => new class implements ResetsUserPasswords
        {
            /** @param  array<string, string>  $input */
            public function reset(mixed $user, array $input): void
            {
                $user->forceFill(['password' => Hash::make($input['password'])])->save();
            }
        });
    }

    /** Breeze's reset routes (its API stack), on the Password facade. */
    protected function defineBreezeResetRoutes(): void
    {
        Route::middleware(['web', 'guest'])->prefix('breeze')->group(function () {
            Route::post('forgot-password', function (Request $request) {
                $status = Password::sendResetLink($request->only('email'));

                if ($status !== Password::RESET_LINK_SENT) {
                    throw ValidationException::withMessages(['email' => __($status)]);
                }

                return ['status' => __($status)];
            });

            Route::post('reset-password', function (Request $request) {
                $status = Password::reset($request->only('email', 'password', 'password_confirmation', 'token'), function (TwoFactorUser $user, string $password) {
                    $user->forceFill(['password' => Hash::make($password)])->save();
                });

                if ($status !== Password::PASSWORD_RESET) {
                    throw ValidationException::withMessages(['email' => __($status)]);
                }

                return ['status' => __($status)];
            });
        });
    }
}
