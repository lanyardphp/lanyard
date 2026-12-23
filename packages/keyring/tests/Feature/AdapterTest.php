<?php

namespace Lanyard\Keyring\Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Keyring\Enums\Assurance as Level;
use Keyring\Enums\Category;
use Keyring\Events\EveryoneSignedOut;
use Keyring\Facades\Keyring;
use Keyring\Factors\Password;
use Keyring\Factors\SingleSignOn;
use Keyring\Factors\Totp;
use Keyring\Login\Verification;
use Keyring\Models\Authenticator;
use Keyring\Sessions\SessionAssurance;
use Keyring\WebAuthn\Profile;
use Lanyard\Assurance\AssuranceRequirement;
use Lanyard\Contracts\Assurance;
use Lanyard\Contracts\HostSessions;
use Lanyard\Contracts\People;
use Lanyard\Contracts\SignInGate;
use Lanyard\Keyring\KeyringAssurance;
use Lanyard\Keyring\KeyringPeople;
use Lanyard\Keyring\KeyringServiceProvider;
use Lanyard\Keyring\KeyringSessions;
use Lanyard\Keyring\Listeners\EndIdpSessions;
use Lanyard\Keyring\Listeners\RecordInSecurityLog;
use Lanyard\Keyring\Tests\Fixtures\Staff;
use Lanyard\Keyring\Tests\Fixtures\User;
use Lanyard\Keyring\Tests\TestCase;
use Lanyard\LanyardServiceProvider;
use Lanyard\Sessions\IdpSessions;
use Lanyard\Testing\FakeHost;
use LogicException;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

/** Keyring behind Lanyard's contracts: its levels, its factors as amr, its way of finding people. */
final class AdapterTest extends TestCase
{
    /**
     * Nothing that ends IdP sessions is kept between events: the listener is
     * made when the event comes, with IdpSessions from the container the
     * events dispatcher was made with.
     */
    public function test_the_listener_that_ends_idp_sessions_is_made_when_each_event_comes(): void
    {
        $this->app->instance(IdpSessions::class, $idpSessions = $this->app->make(IdpSessions::class));
        $made = [];
        $this->app->afterResolving(EndIdpSessions::class, function (EndIdpSessions $listener) use (&$made) {
            $made[] = $listener;
        });

        $this->app->make(Dispatcher::class)->dispatch(new EveryoneSignedOut(0));

        $this->assertCount(1, $made);
        $this->assertSame($idpSessions, (new ReflectionProperty($made[0], 'sessions'))->getValue($made[0]));
    }

    /**
     * Under Octane each request runs in a copy of the app, but the events
     * dispatcher, made at boot, keeps the boot container: the listener comes
     * from that one, never the request's copy, and a new one for each event.
     * What it holds (IdpSessions and down) keeps no request state.
     */
    public function test_under_octane_the_listener_is_made_from_the_boot_container_for_each_event(): void
    {
        $requestsCopy = clone $this->app;
        $requestsCopy->instance(IdpSessions::class, $this->app->make(IdpSessions::class));
        $this->app->instance(IdpSessions::class, $bootIdpSessions = $this->app->make(IdpSessions::class));
        $made = [];
        $this->app->afterResolving(EndIdpSessions::class, function (EndIdpSessions $listener) use (&$made) {
            $made[] = $listener;
        });

        $events = $requestsCopy->make(Dispatcher::class);
        $events->dispatch(new EveryoneSignedOut(0));
        $events->dispatch(new EveryoneSignedOut(0));

        $this->assertSame($this->app->make(Dispatcher::class), $events);
        $this->assertCount(2, $made);
        $this->assertNotSame($made[0], $made[1]);
        $idpSessionsOf = fn (EndIdpSessions $listener) => (new ReflectionProperty($listener, 'sessions'))->getValue($listener);
        $this->assertSame([$bootIdpSessions, $bootIdpSessions], array_map($idpSessionsOf, $made));
    }

    public function test_keyring_is_the_host_unless_the_app_names_classes_of_its_own(): void
    {
        $this->assertInstanceOf(KeyringSessions::class, app(HostSessions::class));
        $this->assertInstanceOf(KeyringAssurance::class, app(Assurance::class));
        $this->assertInstanceOf(KeyringPeople::class, app(People::class));
    }

    public function test_the_levels_are_keyrings_weakest_first(): void
    {
        $this->assertSame(['aal1', 'aal2', 'aal3'], app(Assurance::class)->levels());
    }

    public function test_amr_names_the_factors_that_count_as_rfc_8176_says(): void
    {
        $password = new Verification(Password::KEY, null, [Category::Knowledge]);
        $code = new Verification(Totp::KEY, null, [Category::Possession]);
        $key = new Verification('security-key', null, [Category::Possession], phishingResistant: true, deviceBound: true);
        $passkey = new Verification('passkey', null, [Category::Possession], phishingResistant: true);

        $this->assertSame(['pwd'], KeyringAssurance::amr([$password]));
        $this->assertSame(['pwd', 'otp', 'mfa'], KeyringAssurance::amr([$password, $code]));
        $this->assertSame(['pwd', 'hwk', 'mfa'], KeyringAssurance::amr([$password, $key]));
        $this->assertSame(['swk'], KeyringAssurance::amr([$passkey]));
    }

    public function test_auth_time_is_the_oldest_verification_amr_lists(): void
    {
        $now = now()->getTimestamp();
        app(SessionAssurance::class)->reset([
            new Verification(Password::KEY, null, [Category::Knowledge], at: $now - 120),
            new Verification(Totp::KEY, null, [Category::Possession], at: $now - 60),
        ]);

        $context = app(Assurance::class)->context(Request::create('/'), new AssuranceRequirement('aal1', verifiedSince: null));

        $this->assertSame(['aal2', ['pwd', 'otp', 'mfa'], $now - 120], [$context->acr, $context->amr, $context->authTime]);
    }

    /** As Keyring's step-up docs say: auth_time goes by when a factor was proved, which an identity provider's sign in may put before Keyring checked it. */
    public function test_auth_time_is_when_the_oldest_verification_was_proved_not_when_it_was_checked(): void
    {
        $now = now()->getTimestamp();
        app(SessionAssurance::class)->reset([
            new Verification(Password::KEY, null, [Category::Knowledge], at: $now - 120),
            new Verification(Totp::KEY, null, [Category::Possession], at: $now - 60, authenticatedAt: $now - 900),
        ]);

        $context = app(Assurance::class)->context(Request::create('/'), new AssuranceRequirement('aal1', verifiedSince: null));

        $this->assertSame($now - 900, $context->authTime);
    }

    /** The claim can't be left out, so a factor that didn't say when it was proved counts from when Keyring checked it, never from 1970. */
    public function test_a_verification_proved_at_an_unknown_time_counts_for_auth_time_from_when_it_was_checked(): void
    {
        $now = now()->getTimestamp();
        app(SessionAssurance::class)->reset([
            new Verification(Password::KEY, null, [Category::Knowledge], at: $now - 120, authenticatedAt: Verification::UNKNOWN),
            new Verification(Totp::KEY, null, [Category::Possession], at: $now - 60),
        ]);

        $context = app(Assurance::class)->context(Request::create('/'), new AssuranceRequirement('aal1', verifiedSince: null));

        $this->assertSame($now - 120, $context->authTime);
    }

    public function test_amr_names_only_the_factor_that_holds_aal1_once_aal2_lapsed(): void
    {
        $this->signedInWithPasswordAndCodeThenIdleFor(seconds: 3700); // past AAL2's hour, within the session's two

        $context = app(Assurance::class)->context(Request::create('/'), new AssuranceRequirement('aal1', verifiedSince: null));

        $this->assertSame(['aal1', ['otp']], [$context->acr, $context->amr]);
    }

    public function test_amr_names_nothing_once_every_level_lapsed(): void
    {
        $this->signedInWithPasswordAndCodeThenIdleFor(seconds: 7300); // past the session's two hours, which AAL1 lapses on

        $context = app(Assurance::class)->context(Request::create('/'), new AssuranceRequirement('aal1', verifiedSince: null));

        $this->assertSame(['none', []], [$context->acr, $context->amr]);
    }

    /**
     * As Keyring's step-up docs say: claims for a max_age describe what was
     * proved within it, not the security key from before (AAL3). auth_time
     * is the oldest of what amr lists, the password.
     */
    public function test_with_max_age_acr_and_amr_count_only_what_was_proved_within_it(): void
    {
        $this->actingAs(User::fixture()); // every level within reach afresh, so Keyring asks a level and max_age at once
        $now = now()->getTimestamp();
        app(SessionAssurance::class)->reset([
            new Verification(Profile::SECURITY_KEY, null, [Category::Possession, Category::Inherence], phishingResistant: true, at: $now - 600, deviceBound: true, attested: true),
            new Verification(Password::KEY, null, [Category::Knowledge], at: $now - 90),
            new Verification(Totp::KEY, null, [Category::Possession], at: $now - 60),
        ]);

        $context = app(Assurance::class)->context(Request::create('/'), new AssuranceRequirement('aal1', verifiedSince: $now - 300));

        $this->assertSame(['aal2', ['pwd', 'otp', 'mfa'], $now - 90], [$context->acr, $context->amr, $context->authTime]);
    }

    /**
     * Within a max_age goes by when each factor was proved, as Keyring's
     * freshness does: a sign in through an identity provider checked a
     * moment ago on a session the person started there an hour ago counts
     * for neither the claims nor auth_time, which stays within max_age.
     */
    public function test_with_max_age_a_factor_checked_within_it_but_proved_before_it_counts_for_nothing(): void
    {
        $now = now()->getTimestamp();
        app(SessionAssurance::class)->reset([
            new Verification(SingleSignOn::KEY, null, [Category::Knowledge], at: $now - 50, authenticatedAt: $now - 3600),
            new Verification(Password::KEY, null, [Category::Knowledge], at: $now - 100),
            new Verification(Totp::KEY, null, [Category::Possession], at: $now - 50),
        ]);

        $context = app(Assurance::class)->context(Request::create('/'), new AssuranceRequirement('aal1', verifiedSince: $now - 300));

        $this->assertSame(['aal2', ['pwd', 'otp', 'mfa'], $now - 100], [$context->acr, $context->amr, $context->authTime]);
    }

    /**
     * Without the sign in proved before max_age, the code checked within it
     * is the only factor left: acr says aal1, not the aal2 the two would
     * have held together.
     */
    public function test_with_max_age_the_level_stands_only_on_what_was_proved_within_it(): void
    {
        $this->actingAs(User::fixture()); // every level within reach afresh, so Keyring asks a level and max_age at once
        $now = now()->getTimestamp();
        app(SessionAssurance::class)->reset([
            new Verification(SingleSignOn::KEY, null, [Category::Knowledge], at: $now - 50, authenticatedAt: $now - 3600),
            new Verification(Totp::KEY, null, [Category::Possession], at: $now - 50),
        ]);

        $context = app(Assurance::class)->context(Request::create('/'), new AssuranceRequirement('aal1', verifiedSince: $now - 300));

        $this->assertSame(['aal1', ['otp'], $now - 50], [$context->acr, $context->amr, $context->authTime]);
    }

    /**
     * As Keyring's freshness has it (provedSince()): a factor that can't say
     * when it was proved wasn't proved within max_age, however recently
     * Keyring checked it, so the code checked within it holds aal1 alone.
     */
    public function test_with_max_age_a_factor_proved_at_an_unknown_time_counts_for_nothing(): void
    {
        $this->actingAs(User::fixture()); // every level within reach afresh, so Keyring asks a level and max_age at once
        $now = now()->getTimestamp();
        app(SessionAssurance::class)->reset([
            new Verification(Password::KEY, null, [Category::Knowledge], at: $now - 120, authenticatedAt: Verification::UNKNOWN),
            new Verification(Totp::KEY, null, [Category::Possession], at: $now - 60),
        ]);

        $context = app(Assurance::class)->context(Request::create('/'), new AssuranceRequirement('aal1', verifiedSince: $now - 300));

        $this->assertSame(['aal1', ['otp'], $now - 60], [$context->acr, $context->amr, $context->authTime]);
    }

    /** @return iterable<string, array{int}> how long ago the person came back from the link */
    public static function roundTrips(): iterable
    {
        yield 'within max_age' => [30];
        yield 'before it' => [3600];
    }

    /**
     * Keyring takes a level and a max_age in turn when the account can't
     * freshly prove the level (StepUp::meets()): with a link whose sign ins
     * are never fresh and an authenticator app, and no password, the level
     * stands on the round trip and the app, and only the app has to be
     * within max_age. acr says what Keyring decided, so the code's level
     * meets the client's aal2; amr and auth_time are the app, the proof
     * Keyring took as fresh, never the round trip's unknown time.
     */
    #[DataProvider('roundTrips')]
    public function test_with_max_age_a_level_keyring_takes_in_turn_stands_on_what_still_counts_toward_it(int $cameBack): void
    {
        config(['keyring.sso.providers.fake' => ['driver' => 'oidc', 'issuer' => 'https://idp.test', 'client_id' => 'x', 'client_secret' => 'y', 'freshness' => 'never']]);
        Keyring::factors([Password::class, Totp::class, SingleSignOn::class]);
        // No password: as signed in, never saved (the table requires one).
        $user = User::withPasswordOnly()->forceFill(['password' => null]);
        $sso = Authenticator::factory()->sso()->established()->for($user, 'authenticatable')->create();
        $totp = Authenticator::factory()->totp()->established()->for($user, 'authenticatable')->create();
        $this->actingAs($user);
        $now = now()->getTimestamp();
        app(SessionAssurance::class)->reset([
            new Verification(SingleSignOn::KEY, (string) $sso->id, [Category::Knowledge], at: $now - $cameBack, authenticatedAt: Verification::UNKNOWN),
            new Verification(Totp::KEY, (string) $totp->id, [Category::Possession], at: $now - 10),
        ]);
        $requirement = new AssuranceRequirement('aal2', verifiedSince: $now - 300);

        $this->assertTrue(app(Assurance::class)->meets($this->navigation(), $requirement));
        $context = app(Assurance::class)->context($this->navigation(), $requirement);

        $this->assertSame(['aal2', ['otp'], $now - 10], [$context->acr, $context->amr, $context->authTime]);
    }

    /**
     * The claims say every method in amr was proved at or after auth_time:
     * where Keyring takes the level in turn, the link's sign in an hour ago
     * still holds aal2 beside the app, but only the app was proved since
     * the moment, so amr names the app alone, never an mfa that rests on
     * the older sign in.
     */
    public function test_where_keyring_takes_a_level_in_turn_every_method_in_amr_was_proved_at_or_after_auth_time(): void
    {
        config(['keyring.sso.providers.fake' => ['driver' => 'oidc', 'issuer' => 'https://idp.test', 'client_id' => 'x', 'client_secret' => 'y', 'freshness' => 'never']]);
        Keyring::factors([Password::class, Totp::class, SingleSignOn::class]);
        // No password: as signed in, never saved (the table requires one).
        $user = User::withPasswordOnly()->forceFill(['password' => null]);
        $sso = Authenticator::factory()->sso()->established()->for($user, 'authenticatable')->create();
        $totp = Authenticator::factory()->totp()->established()->for($user, 'authenticatable')->create();
        $this->actingAs($user);
        $now = now()->getTimestamp();
        $verifications = [
            new Verification(SingleSignOn::KEY, (string) $sso->id, [Category::Knowledge], at: $now - 30, authenticatedAt: $now - 3600),
            new Verification(Totp::KEY, (string) $totp->id, [Category::Possession], at: $now - 10),
        ];
        app(SessionAssurance::class)->reset($verifications);
        $requirement = new AssuranceRequirement('aal2', verifiedSince: $now - 300);

        $this->assertTrue(app(Assurance::class)->meets($this->navigation(), $requirement));
        $context = app(Assurance::class)->context($this->navigation(), $requirement);

        $provedSinceAuthTime = array_values(array_filter($verifications, fn (Verification $verification) => $verification->provedAt() >= $context->authTime));
        $this->assertSame(KeyringAssurance::amr($provedSinceAuthTime), $context->amr);
        $this->assertSame(['aal2', ['otp'], $now - 10], [$context->acr, $context->amr, $context->authTime]);
    }

    /** At AAL1 the factor reported is the one proved last, not the one checked last on an older sign in. */
    public function test_at_aal1_amr_names_the_factor_proved_last(): void
    {
        $now = now()->getTimestamp();
        app(SessionAssurance::class)->reset([
            new Verification(Password::KEY, null, [Category::Knowledge], at: $now - 100),
            new Verification(SingleSignOn::KEY, null, [Category::Knowledge], at: $now - 50, authenticatedAt: $now - 3600),
        ]);

        $context = app(Assurance::class)->context(Request::create('/'), new AssuranceRequirement('aal1', verifiedSince: null));

        $this->assertSame(['aal1', ['pwd'], $now - 100], [$context->acr, $context->amr, $context->authTime]);
    }

    public function test_a_session_meets_what_it_has_proved(): void
    {
        $this->actingAs(User::fixture())->withAssurance(Level::AAL3);
        $requirement = new AssuranceRequirement('aal3', verifiedSince: now()->getTimestamp() - 60);

        $this->assertTrue(app(Assurance::class)->meets($this->navigation(), $requirement));
        $this->assertNull(app(Assurance::class)->stepUp($this->navigation(), $requirement));
    }

    /** @return iterable<string, array{string, ?int, bool}> what a session at AAL1, verified ten minutes ago, falls short of (a level, and a verification within so many seconds), and whether the account is password only */
    public static function requirementsTheSessionFallsShortOf(): iterable
    {
        yield 'a level to confirm' => ['aal3', null, false];
        yield 'a level to add a key for first' => ['aal3', null, true];
        yield 'a verification within max_age' => ['aal1', 60, false];
    }

    /** For a silent request: no confirm attempt, no page to come back to and no page to carry on to after enrolling. */
    #[DataProvider('requirementsTheSessionFallsShortOf')]
    public function test_asking_whether_the_session_meets_a_requirement_leaves_the_session_as_it_was(string $acr, ?int $withinSeconds, bool $passwordOnly): void
    {
        $requirement = new AssuranceRequirement($acr, $withinSeconds === null ? null : now()->getTimestamp() - $withinSeconds);
        $this->actingAs($passwordOnly ? User::withPasswordOnly() : User::fixture())->withAssurance(Level::AAL1)->freshAt(now()->subMinutes(10));
        $before = session()->all();

        $this->assertFalse(app(Assurance::class)->meets($this->navigation(), $requirement));
        $this->assertSame($before, session()->all());

        // Keyring's step-up for the same request does change it.
        $this->assertNotNull(app(Assurance::class)->stepUp($this->navigation(), $requirement));
        $this->assertNotSame($before, session()->all());
    }

    public function test_a_login_finds_the_person_as_keyring_does_at_sign_in(): void
    {
        $user = User::fixture('Ada');

        $this->assertSame($user->getKey(), app(People::class)->findByLogin("  {$user->email}  ")?->getAuthIdentifier());
        $this->assertSame($user->getKey(), app(People::class)->findByLogin(strtoupper($user->email))?->getAuthIdentifier());
        $this->assertNull(app(People::class)->findByLogin('nobody@example.test'));
    }

    public function test_who_may_sign_in_is_keyrings_answer(): void
    {
        $ada = User::fixture('Ada');
        $grace = User::fixture('Grace');
        Keyring::allowSignInWhen(fn (User $user) => $user->isNot($ada));

        $this->assertInstanceOf(KeyringPeople::class, app(SignInGate::class));
        $this->assertFalse(app(SignInGate::class)->allowsSignIn($ada));
        $this->assertTrue(app(SignInGate::class)->allowsSignIn($grace));
    }

    public function test_the_apps_own_classes_in_config_win(): void
    {
        config(['lanyard.adapter.sessions' => FakeHost::class]);
        new LanyardServiceProvider($this->app)->register();

        $this->assertInstanceOf(FakeHost::class, app(HostSessions::class));
    }

    /** Keyring's sweep is off until an app sets it; the adapter turns it on, as Lanyard counts on it to hear of every ended session. */
    public function test_keyrings_sweep_runs_every_minute(): void
    {
        $this->assertSame('*/1 * * * *', $this->scheduled('keyring:sweep')?->expression);
    }

    #[DefineEnvironment('sweepingEveryFiveMinutes')]
    public function test_keyrings_sweep_runs_as_often_as_the_app_set(): void
    {
        $this->assertSame('*/5 * * * *', $this->scheduled('keyring:sweep')?->expression);
    }

    /** On the cache driver keyring:sweep has nothing to sweep, so the adapter doesn't schedule it there. */
    #[DefineEnvironment('onTheCacheDriver')]
    public function test_keyrings_sweep_is_left_off_on_the_cache_driver(): void
    {
        $this->assertNull($this->scheduled('keyring:sweep'));
    }

    #[DefineEnvironment('leavingKeyringsSweepAsTheAppHasIt')]
    public function test_an_app_can_keep_keyrings_sweep_off(): void
    {
        $this->assertNull(config('keyring.sessions.sweep_every'));
        $this->assertNull($this->scheduled('keyring:sweep'));
    }

    protected function sweepingEveryFiveMinutes(Application $app): void
    {
        $app->make(Repository::class)->set('keyring.sessions.sweep_every', '5m');
    }

    protected function onTheCacheDriver(Application $app): void
    {
        $app->make(Repository::class)->set('keyring.sessions.driver', 'cache');
    }

    protected function leavingKeyringsSweepAsTheAppHasIt(Application $app): void
    {
        $app->make(Repository::class)->set('lanyard-keyring.sweep', false);
    }

    /** A cached config already has them (config:cache boots the providers before it writes the file): each is there once. */
    #[DefineEnvironment('keyringsListsHoldingLanyardsEntries')]
    public function test_lanyards_entries_are_in_keyrings_lists_once(): void
    {
        $this->assertSame(['lanyard.authorize'], config('keyring.sessions.continue_as_guest'));
        $this->assertSame(RecordInSecurityLog::TYPES, config('keyring.security_log.unlisted'));
    }

    protected function keyringsListsHoldingLanyardsEntries(Application $app): void
    {
        $app->make(Repository::class)->set([
            'keyring.sessions.continue_as_guest' => ['lanyard.authorize'],
            'keyring.security_log.unlisted' => RecordInSecurityLog::TYPES,
        ]);
    }

    private function scheduled(string $command): ?Event
    {
        return collect(app(Schedule::class)->events())->first(fn (Event $event) => str_contains((string) $event->command, $command));
    }

    /** A browser's top-level visit to a silent authorize request, with this test's session: the kind Keyring would save as a page to come back to. */
    private function navigation(): Request
    {
        $request = Request::create('/oidc/authorize?prompt=none', server: ['HTTP_SEC_FETCH_MODE' => 'navigate', 'HTTP_SEC_FETCH_DEST' => 'document']);
        $request->setLaravelSession(app(Session::class));

        return $request;
    }

    /** A password, then a code (AAL2), then nothing until now: this request finds whichever levels lapsed meanwhile. */
    private function signedInWithPasswordAndCodeThenIdleFor(int $seconds): void
    {
        $now = now()->getTimestamp();
        $assurance = app(SessionAssurance::class);
        $assurance->reset([
            new Verification(Password::KEY, null, [Category::Knowledge], at: $now - $seconds - 20),
            new Verification(Totp::KEY, null, [Category::Possession], at: $now - $seconds - 10),
        ]);
        session([SessionAssurance::ACTIVE => $now - $seconds]);

        $assurance->touch();
    }

    /** Keyring's credential changes and sessions name people by ID among Keyring's users, so Lanyard's guard has to find them in the same table. */
    public function test_keyrings_guard_and_lanyards_must_share_one_user_provider(): void
    {
        config(['auth.providers.staff' => ['driver' => 'eloquent', 'model' => Staff::class], 'auth.guards.staff' => ['driver' => 'session', 'provider' => 'staff']]);
        config(['lanyard.guard' => 'staff']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('keyring.guard\'s ("users") isn\'t lanyard.guard\'s ("staff"). Set lanyard.guard in config/lanyard.php to Keyring\'s guard (keyring.guard).');

        (new KeyringServiceProvider($this->app))->packageBooted();
    }

    public function test_keyrings_password_broker_must_be_on_lanyards_user_provider_too(): void
    {
        config(['auth.providers.staff' => ['driver' => 'eloquent', 'model' => Staff::class], 'auth.passwords.staff' => ['provider' => 'staff', 'table' => 'password_reset_tokens']]);
        config(['keyring.passwords.broker' => 'staff']);

        $this->expectException(LogicException::class);
        // Setting lanyard.guard wouldn't help: Keyring's guard is on "users" too.
        $this->expectExceptionMessage('Keyring\'s password broker\'s ("staff") isn\'t lanyard.guard\'s ("users"). Set keyring.passwords.broker to a broker in config/auth.php whose provider is "users", or that broker\'s provider to "users".');

        (new KeyringServiceProvider($this->app))->packageBooted();
    }

    /**
     * Names resolved as Laravel's auth manager resolves them, and providers
     * compared by their config: a guard without a provider (the default
     * one), the same provider under two names, and lanyard.guard null (the
     * default guard) all share one.
     *
     * @param  array<string, mixed>  $config
     */
    #[DataProvider('oneUserProvider')]
    public function test_one_user_provider_however_its_named_boots(array $config): void
    {
        config($config);

        (new KeyringServiceProvider($this->app))->packageBooted();

        $this->assertTrue($this->app->isBooted());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function oneUserProvider(): array
    {
        $users = ['driver' => 'eloquent', 'model' => User::class];

        return [
            'a guard with no provider' => [['auth.defaults.provider' => 'users', 'auth.guards.keyring' => ['driver' => 'session'], 'keyring.guard' => 'keyring']],
            'the same provider under two names' => [['auth.providers.people' => $users, 'auth.providers.users' => $users, 'auth.guards.keyring' => ['driver' => 'session', 'provider' => 'people'], 'keyring.guard' => 'keyring']],
            'lanyard.guard null' => [['lanyard.guard' => null]],
        ];
    }
}
