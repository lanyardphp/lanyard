<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Auth\DatabaseUserProvider;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Lanyard\Connect\SsoDomains;
use Lanyard\Connect\Tests\Fixtures\TwoFactorUser;
use Lanyard\Connect\Tests\TestCase;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\FortifyServiceProvider;
use Orchestra\Testbench\Attributes\DefineRoute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Threat (c) at login: the password path is closed for a user whose stored
 * email is at an SSO domain (Company.com here), however the host's login
 * checks the password: Auth::attempt() as Breeze does; Fortify's own login
 * with two-factor on, which checks it through the user provider and never
 * the guard, so no Validated event fires; and Fortify::authenticateUsing()
 * calling the connector's check. Refused before anyone is signed in or
 * challenged, in every spelling of the domain; another domain signs in.
 */
class PasswordPathTest extends TestCase
{
    private const string RECOVERY_CODE = 'a-recovery-code-of-the-persons';

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), FortifyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.providers.users.model', TwoFactorUser::class);
        $app['config']->set('auth.providers.people', ['driver' => 'database', 'table' => 'users']);
        $app['config']->set('auth.guards.people', ['driver' => 'session', 'provider' => 'people']);
        $app['config']->set('fortify.views', false);
        $app['config']->set('fortify.features', [Features::twoFactorAuthentication(['confirm' => true])]);
        $app['config']->set('lanyard-connect.domains', ['Company.com' => 'company']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The guard's and Fortify's timeboxes pad a refusal to 200ms of real time.
        Sleep::fake();
    }

    protected function tearDown(): void
    {
        Fortify::$authenticateUsingCallback = null;

        parent::tearDown();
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

    #[Test]
    #[DataProvider('spellingsOfAnEmailAtTheSsoDomain')]
    #[DefineRoute('definePasswordLogin')]
    public function auth_attempt_refuses_a_user_at_an_sso_domain(string $email): void
    {
        $this->user($email);

        $this->post('/login', ['email' => $email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'company.com accounts sign in with single sign-on.']);

        $this->assertGuest();
    }

    #[Test]
    #[DataProvider('spellingsOfAnEmailAtTheSsoDomain')]
    public function fortify_with_two_factor_refuses_a_user_at_an_sso_domain_before_the_challenge(string $email): void
    {
        $this->user($email);

        $this->postJson('/login', ['email' => $email, 'password' => 'password'])
            ->assertJsonValidationErrors(['email' => 'company.com accounts sign in with single sign-on.'])
            ->assertSessionMissing('login.id');

        $this->assertGuest();
    }

    #[Test]
    #[DataProvider('spellingsOfAnEmailAtTheSsoDomain')]
    public function fortify_authenticate_using_with_the_connectors_check_refuses_a_user_at_an_sso_domain(string $email): void
    {
        $this->user($email);
        $this->authenticateUsingTheConnectorsCheck();

        $this->postJson('/login', ['email' => $email, 'password' => 'password'])
            ->assertJsonValidationErrors(['email' => 'company.com accounts sign in with single sign-on.'])
            ->assertSessionMissing('login.id');

        $this->assertGuest();
    }

    #[Test]
    #[DefineRoute('definePasswordLogin')]
    public function auth_attempt_signs_in_a_user_at_another_domain(): void
    {
        $alice = $this->user('alice@example.com');

        $this->post('/login', ['email' => 'alice@example.com', 'password' => 'password'])->assertRedirect(url('/'));

        $this->assertAuthenticatedAs($alice);
    }

    /** @return array<string, array{bool}> */
    public static function fortifyLogins(): array
    {
        return [
            'its own' => [false],
            'authenticateUsing with the check' => [true],
        ];
    }

    #[Test]
    #[DataProvider('fortifyLogins')]
    public function fortify_signs_in_a_user_at_another_domain_through_the_two_factor_challenge(bool $authenticateUsing): void
    {
        $alice = $this->user('alice@example.com');

        if ($authenticateUsing) {
            $this->authenticateUsingTheConnectorsCheck();
        }

        $this->postJson('/login', ['email' => 'alice@example.com', 'password' => 'password'])->assertOk()->assertJson(['two_factor' => true]);
        $this->assertGuest();

        $this->postJson('/two-factor-challenge', ['recovery_code' => self::RECOVERY_CODE])->assertNoContent();
        $this->assertAuthenticatedAs($alice);
    }

    /** @return array<string, array{string}> */
    public static function guards(): array
    {
        return [
            'eloquent' => ['web'],
            'database' => ['people'],
        ];
    }

    /**
     * Each guard's user provider, whatever checks a password through it; a
     * wrong password still reads as a wrong one, so the refusal tells only
     * the person who knows it.
     */
    #[Test]
    #[DataProvider('guards')]
    public function every_guards_user_provider_refuses_the_right_password_of_a_user_at_an_sso_domain(string $guard): void
    {
        $this->user('bob@company.com');
        $this->user('alice@example.com');
        $this->assertInstanceOf(SessionGuard::class, $sessionGuard = Auth::guard($guard));
        $provider = $sessionGuard->getProvider();
        $bob = $provider->retrieveByCredentials(['email' => 'bob@company.com']);
        $alice = $provider->retrieveByCredentials(['email' => 'alice@example.com']);
        $this->assertNotNull($bob);
        $this->assertNotNull($alice);

        $this->assertFalse($provider->validateCredentials($bob, ['password' => 'not-the-password']));
        $this->assertTrue($provider->validateCredentials($alice, ['password' => 'password']));

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('company.com accounts sign in with single sign-on.');
        $provider->validateCredentials($bob, ['password' => 'password']);
    }

    /**
     * The address typed decides, before anyone is looked up: the right
     * password, a wrong one and an address nobody has all get the same
     * refusal, so a login at an SSO domain tells neither whether a password
     * is right nor whether the account exists.
     *
     * @return array<string, array{string, string}>
     */
    public static function loginsAtTheSsoDomain(): array
    {
        return [
            'the right password' => ['bob@company.com', 'password'],
            'a wrong password' => ['bob@company.com', 'not-the-password'],
            'an address nobody has' => ['nobody@company.com', 'password'],
        ];
    }

    #[Test]
    #[DataProvider('loginsAtTheSsoDomain')]
    #[DefineRoute('definePasswordLogin')]
    public function auth_attempt_refuses_a_login_at_an_sso_domain_the_same_whatever_the_password(string $email, string $password): void
    {
        $this->user('bob@company.com');

        $this->post('/login', ['email' => $email, 'password' => $password])
            ->assertSessionHasErrors(['email' => 'company.com accounts sign in with single sign-on.']);

        $this->assertGuest();
    }

    #[Test]
    #[DataProvider('loginsAtTheSsoDomain')]
    public function fortify_with_two_factor_refuses_a_login_at_an_sso_domain_the_same_whatever_the_password(string $email, string $password): void
    {
        $this->user('bob@company.com');

        $this->postJson('/login', ['email' => $email, 'password' => $password])
            ->assertJsonValidationErrors(['email' => 'company.com accounts sign in with single sign-on.'])
            ->assertSessionMissing('login.id');

        $this->assertGuest();
    }

    /**
     * Each guard's user provider refuses a login typed at an SSO domain
     * before it looks anyone up, whoever the address belongs to.
     */
    #[Test]
    #[DataProvider('guards')]
    public function every_guards_user_provider_refuses_a_login_at_an_sso_domain_before_looking_anyone_up(string $guard): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('company.com accounts sign in with single sign-on.');
        Auth::guard($guard)->attempt(['email' => 'nobody@company.com', 'password' => 'password']);
    }

    /**
     * Still Laravel's own provider to code that asks, as Lanyard does before
     * it ends a deleted user's sessions and forgets their subjects.
     */
    #[Test]
    public function each_user_provider_is_still_laravels_eloquent_or_database_one(): void
    {
        $this->assertInstanceOf(EloquentUserProvider::class, Auth::createUserProvider('users'));
        $this->assertInstanceOf(DatabaseUserProvider::class, Auth::createUserProvider('people'));
    }

    /** A user of the app's own login, with Fortify's two-factor authentication confirmed. */
    private function user(string $email): TwoFactorUser
    {
        return TwoFactorUser::query()->create([
            'email' => $email,
            'password' => Hash::make('password'),
            'two_factor_secret' => encrypt('A-TWO-FACTOR-SECRET'),
            'two_factor_recovery_codes' => encrypt(json_encode([self::RECOVERY_CODE], JSON_THROW_ON_ERROR)),
            'two_factor_confirmed_at' => now(),
        ]);
    }

    /** As the README has it. */
    private function authenticateUsingTheConnectorsCheck(): void
    {
        Fortify::authenticateUsing(function (Request $request) {
            $user = TwoFactorUser::query()->where('email', $request->string('email')->value())->first();

            if ($user && Hash::check($request->string('password')->value(), (string) $user->password)) {
                app(SsoDomains::class)->assertMayUsePassword($user);

                return $user;
            }

            return null;
        });
    }
}
