<?php

namespace Lanyard\Connect\Tests\Feature;

use Closure;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Lanyard\Connect\Providers;
use Lanyard\Connect\ShadowUsers;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\Fixtures\Admin;
use Lanyard\Connect\Tests\Fixtures\User;
use Lanyard\Connect\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\Attributes\DefineRoute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * A user of the app's own login connects their SSO identity, and the
 * threats around it: the identity of someone else linked by email or by a
 * link the attacker started.
 */
class AccountLinkingTest extends TestCase
{
    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bob = User::query()->create(['email' => 'bob@example.com', 'password' => Hash::make('bobs-password')]);
        $this->bob->markEmailAsVerified();
    }

    #[Test]
    public function a_signed_in_user_connects_their_sso_identity_and_signs_in_with_it_from_then_on(): void
    {
        $idp = new FakeIdp;
        $query = $this->authorizeQuery($this->actingAs($this->bob)->from('/settings')->post('/auth/link'));

        $this->answer($idp, $query)->assertRedirect(url('/settings'));

        $this->assertAuthenticatedAs($this->bob);
        $this->assertSame(['issuer' => 'https://idp.example', 'sub' => 'pairwise-sub-1', 'user_id' => (string) $this->bob->id], (array) DB::table('sso_identities')->select('issuer', 'sub', 'user_id')->sole());

        $this->post('/logout');
        $this->signIn($idp)->assertRedirect(url('/'));

        $this->assertAuthenticatedAs($this->bob);
        $this->assertSame(1, User::query()->count());
    }

    #[Test]
    public function only_a_signed_in_user_starts_a_link_and_only_by_a_post(): void
    {
        new FakeIdp;

        $this->post('/auth/link')->assertRedirect(route('login'));
        $this->actingAs($this->bob)->get('/auth/link')->assertMethodNotAllowed();
    }

    #[Test]
    public function an_identity_linked_to_another_user_is_not_linked_again(): void
    {
        $idp = new FakeIdp;
        $this->signIn($idp);
        $shadow = User::query()->whereKeyNot($this->bob->id)->sole();
        $this->post('/logout');

        $query = $this->authorizeQuery($this->actingAs($this->bob)->post('/auth/link'));

        $this->answer($idp, $query)->assertSessionHas('error', 'Connecting your account failed: that account, or yours, is already connected to another.');
        $this->assertAuthenticatedAs($this->bob);
        $this->assertSame([(string) $shadow->id], DB::table('sso_identities')->pluck('user_id')->all());
    }

    #[Test]
    public function a_user_linked_to_one_person_of_a_provider_links_no_second(): void
    {
        $idp = new FakeIdp;
        $provider = app(Providers::class)->named();
        app(ShadowUsers::class)->link($provider, 'bobs-sub', $this->bob);

        $this->assertTrue(app(ShadowUsers::class)->link($provider, 'bobs-sub', $this->bob), 'The same pair again.');

        $idp->sub = 'someone-elses-sub';
        $query = $this->authorizeQuery($this->actingAs($this->bob)->post('/auth/link'));

        $this->answer($idp, $query)->assertSessionHas('error', 'Connecting your account failed: that account, or yours, is already connected to another.');
        $this->assertSame(['bobs-sub'], DB::table('sso_identities')->pluck('sub')->all());
    }

    #[Test]
    public function a_link_started_in_another_browser_links_nothing(): void
    {
        $idp = new FakeIdp;
        $mallory = User::query()->create(['email' => 'mallory@example.com', 'password' => Hash::make('mallorys-password')]);
        // Mallory starts a link in her browser and sends Bob the callback with her code.
        $query = $this->authorizeQuery($this->actingAs($mallory)->post('/auth/link'));
        $this->flushSession();

        $this->actingAs($this->bob)->answer($idp, $query)->assertSessionHas('error', 'That sign in link expired or was not started here. Try again.');

        $this->assertAuthenticatedAs($this->bob);
        $this->assertSame(0, DB::table('sso_identities')->count());
    }

    #[Test]
    public function a_link_finished_by_another_user_of_the_same_browser_links_nothing(): void
    {
        $idp = new FakeIdp;
        $alice = User::query()->create(['email' => 'alice@example.com']);
        $query = $this->authorizeQuery($this->actingAs($this->bob)->post('/auth/link'));

        $this->actingAs($alice)->answer($idp, $query)->assertSessionHas('error', 'Connecting your account failed: it was started by someone else. Sign in and try again.');

        $this->assertAuthenticatedAs($alice);
        $this->assertSame(0, DB::table('sso_identities')->count());
    }

    #[Test]
    public function a_links_callback_replayed_links_nothing_more(): void
    {
        $idp = new FakeIdp;
        $query = $this->authorizeQuery($this->actingAs($this->bob)->post('/auth/link'));
        $this->answer($idp, $query);

        $this->get('/auth/callback?'.http_build_query(['code' => 'the-code', 'state' => $query['state'], 'iss' => $idp->issuer]))
            ->assertSessionHas('error', 'That sign in link expired or was not started here. Try again.');

        $this->assertCount(1, $idp->tokenRequests);
        $this->assertSame(1, DB::table('sso_identities')->count());
    }

    #[Test]
    public function a_trusted_providers_verified_email_links_a_first_sign_in_to_a_user_without_a_password(): void
    {
        $idp = new FakeIdp(config: ['link_by_verified_email' => true]);
        $invited = User::query()->create(['email' => 'carol@example.com']);
        $invited->markEmailAsVerified();

        $this->signIn($idp, ['email' => 'carol@example.com', 'email_verified' => true]);

        $this->assertAuthenticatedAs($invited);
        $this->assertSame((string) $invited->id, DB::table('sso_identities')->sole()->user_id);
    }

    /**
     * Pre-account takeover: someone set up an account with the person's
     * email before the person signed in with SSO.
     *
     * @param  array<string, mixed>  $provider  merged over the provider's config
     * @param  array<string, mixed>  $user  the existing user
     * @param  array<string, mixed>  $claims  the sign in's
     */
    #[Test]
    #[DataProvider('emailsThatLinkNobody')]
    public function an_email_links_nobody_but_a_user_without_a_password_on_a_trusted_providers_verification(array $provider, array $user, array $claims): void
    {
        $idp = new FakeIdp(config: $provider);
        $existing = User::query()->create($user);

        $this->signIn($idp, $claims);

        $this->assertAuthenticatedAs($shadow = User::query()->whereKeyNot([$this->bob->id, $existing->id])->sole());
        $this->assertSame((string) $shadow->id, DB::table('sso_identities')->sole()->user_id);
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>, array<string, mixed>}> */
    public static function emailsThatLinkNobody(): array
    {
        $trusted = ['link_by_verified_email' => true];
        $verified = ['email' => 'carol@example.com', 'email_verified' => true];
        $verifiedHere = ['email' => 'carol@example.com', 'email_verified_at' => '2026-11-01 00:00:00'];

        return [
            'a user with a password' => [$trusted, ['email' => 'carol@example.com', 'password' => 'a-hash'], $verified],
            'a provider not marked trusted' => [[], ['email' => 'carol@example.com'], $verified],
            'an unverified email' => [$trusted, ['email' => 'carol@example.com'], ['email' => 'carol@example.com', 'email_verified' => false]],
            'verified as a string' => [$trusted, ['email' => 'carol@example.com'], ['email' => 'carol@example.com', 'email_verified' => 'true']],
            // Each again with the address verified here as well, so the one condition alone refuses.
            'a user with a password, the address verified here' => [$trusted, [...$verifiedHere, 'password' => 'a-hash'], $verified],
            'a provider not marked trusted, the address verified here' => [[], $verifiedHere, $verified],
            'an unverified email, the address verified here' => [$trusted, $verifiedHere, [...$verified, 'email_verified' => false]],
            'verified as a string, the address verified here' => [$trusted, $verifiedHere, [...$verified, 'email_verified' => 'true']],
            'an address never verified here' => [$trusted, ['email' => 'carol@example.com'], $verified],
            // Exactly the address: MySQL's collations compare without case or accents.
            'the address in another case' => [$trusted, $verifiedHere, [...$verified, 'email' => 'Carol@Example.com']],
            'an accented look-alike of the address' => [$trusted, $verifiedHere, [...$verified, 'email' => 'carol@exämple.com']],
        ];
    }

    /**
     * Email finds and links an account only when it was granted: the app
     * asked for the email scope, and the provider gave the address.
     *
     * @param  array<string, mixed>  $provider  merged over the provider's config
     * @param  array<string, mixed>  $claims  the ID token's
     */
    #[Test]
    #[DataProvider('signInsWithoutTheEmailScope')]
    public function a_sign_in_without_the_email_scope_finds_and_links_nobody_by_email(array $provider, array $claims): void
    {
        $idp = new FakeIdp(config: ['link_by_verified_email' => true, ...$provider]);
        $idp->userinfo = ['name' => 'Carol'];
        $carol = User::query()->create(['email' => 'carol@example.com', 'email_verified_at' => '2026-11-01 00:00:00']);

        $this->signIn($idp, $claims);

        $this->assertAuthenticatedAs($shadow = User::query()->whereKeyNot([$this->bob->id, $carol->id])->sole());
        $this->assertSame((string) $shadow->id, DB::table('sso_identities')->sole()->user_id);
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function signInsWithoutTheEmailScope(): array
    {
        return [
            'not asked for, though the provider sends the address' => [['scopes' => ['openid', 'profile']], ['email' => 'carol@example.com', 'email_verified' => true]],
            'not granted: no address' => [[], []],
        ];
    }

    /** Pre-account takeover, the safe way round: an identity is linked to Bob's account only by Bob, signed in with his password. */
    #[Test]
    #[DefineRoute('definePasswordLogin')]
    #[DefineRoute('definePasswordConfirmation')]
    public function an_sso_identity_with_the_address_of_a_local_account_with_a_password_links_to_it_only_once_its_owner_signs_in_and_connects_it(): void
    {
        $idp = new FakeIdp(config: ['link_by_verified_email' => true]);
        $this->bob->markEmailAsVerified();
        $bobsAddress = ['email' => 'bob@example.com', 'email_verified' => true];

        $this->signIn($idp, $bobsAddress);

        $this->assertNotSame($this->bob->id, auth()->id());
        $this->post('/logout');

        $idp->sub = 'bobs-sub';
        $this->post('/login', ['email' => 'bob@example.com', 'password' => 'bobs-password']);
        $this->post('/confirm-password', ['password' => 'bobs-password']);
        $this->answer($idp, $this->authorizeQuery($this->post('/auth/link')), $bobsAddress);

        $this->assertAuthenticatedAs($this->bob);
        $this->assertSame((string) $this->bob->id, DB::table('sso_identities')->where('sub', 'bobs-sub')->value('user_id'));
        $this->assertNotSame((string) $this->bob->id, DB::table('sso_identities')->where('sub', 'pairwise-sub-1')->value('user_id'));
    }

    #[Test]
    #[DefineRoute('definePasswordLogin')]
    #[DefineRoute('definePasswordConfirmation')]
    #[DataProvider('linkMethods')]
    public function connecting_and_disconnecting_need_a_recently_confirmed_password(string $method): void
    {
        new FakeIdp;
        $this->post('/login', ['email' => 'bob@example.com', 'password' => 'bobs-password']);

        $this->call($method, '/auth/link')->assertRedirect(route('password.confirm'));
        $this->post('/confirm-password', ['password' => 'not-bobs-password'])->assertSessionHasErrors('password');
        $this->call($method, '/auth/link')->assertRedirect(route('password.confirm'));

        $this->post('/confirm-password', ['password' => 'bobs-password'])->assertSessionHasNoErrors();
        $this->assertNotSame(route('password.confirm'), $this->call($method, '/auth/link')->headers->get('Location'));

        $this->travel(10801)->seconds();
        $this->call($method, '/auth/link')->assertRedirect(route('password.confirm'));
    }

    /** @return array<string, array{string}> */
    public static function linkMethods(): array
    {
        return ['connecting' => ['POST'], 'disconnecting' => ['DELETE']];
    }

    #[Test]
    #[DefineEnvironment('withAConfirmationOfAMinute')]
    #[DefineRoute('definePasswordConfirmation')]
    #[DataProvider('linkMethods')]
    public function the_confirmation_is_middleware_the_app_may_choose(string $method): void
    {
        new FakeIdp;
        $this->actingAs($this->bob);

        $this->travel(61)->seconds();

        $this->call($method, '/auth/link')->assertRedirect(route('password.confirm'));
    }

    protected function withAConfirmationOfAMinute(Application $app): void
    {
        $app['config']->set('lanyard-connect.routes.link_middleware', [RequirePassword::using(null, 60)]);
    }

    /** One can't confirm a password one hasn't got, so no session vouches for linking a user without one. */
    #[Test]
    public function a_user_without_a_password_connects_nothing_whatever_their_session_says(): void
    {
        $idp = new FakeIdp;
        $carol = User::query()->create(['email' => 'carol@example.com']);
        $query = $this->authorizeQuery($this->actingAs($carol)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->post('/auth/link'));

        $this->answer($idp, $query)->assertSessionHas('error', 'Connecting your account failed: it needs your password, and your account has none.');

        $this->assertAuthenticatedAs($carol);
        $this->assertSame(0, DB::table('sso_identities')->count());
    }

    /**
     * An address nobody verified may be someone else's, who would find the
     * identity linked to their account: an app that verifies addresses
     * (MustVerifyEmail) links only a user who verified theirs.
     */
    #[Test]
    public function a_user_whose_address_nobody_verified_connects_nothing(): void
    {
        $idp = new FakeIdp;
        $carol = User::query()->create(['email' => 'carol@example.com', 'password' => Hash::make('carols-password')]);
        $query = $this->authorizeQuery($this->actingAs($carol)->post('/auth/link'));

        $this->answer($idp, $query)->assertSessionHas('error', 'Connecting your account failed: verify your email address first.');

        $this->assertAuthenticatedAs($carol);
        $this->assertSame(0, DB::table('sso_identities')->count());
    }

    #[Test]
    #[DataProvider('linkMethods')]
    public function connecting_and_disconnecting_check_the_csrf_token(string $method): void
    {
        new FakeIdp;
        // The check is skipped while running unit tests.
        $this->app?->detectEnvironment(fn () => 'local');

        $this->actingAs($this->bob)->call($method, '/auth/link')->assertStatus(419);
        $this->call($method, '/auth/link', ['_token' => session()->token()])->assertRedirect();
    }

    /** @param  Closure(self): mixed  $signOut */
    #[Test]
    #[DataProvider('signOuts')]
    public function a_link_finished_after_signing_out_links_nothing(Closure $signOut, string $error): void
    {
        $idp = new FakeIdp;
        $query = $this->authorizeQuery($this->actingAs($this->bob)->post('/auth/link'));

        $signOut($this);

        $this->answer($idp, $query)->assertSessionHas('error', $error);
        $this->assertGuest();
        $this->assertSame(0, DB::table('sso_identities')->count());
    }

    /** @return array<string, array{Closure(self): mixed, string}> */
    public static function signOuts(): array
    {
        return [
            'through the connector, which ends the session' => [fn (self $test) => $test->post('/logout'), 'That sign in link expired or was not started here. Try again.'],
            'by a logout that keeps the session' => [fn () => Auth::guard()->logout(), 'Connecting your account failed: it was started by someone else. Sign in and try again.'],
        ];
    }

    /** @param  string|null  $subjectColumn  users.subject_column */
    #[Test]
    #[DataProvider('whereSubjectsAreKept')]
    public function a_user_disconnects_their_sso_identity_and_signs_in_with_it_as_someone_new_from_then_on(?string $subjectColumn): void
    {
        config(['lanyard-connect.users.subject_column' => $subjectColumn]);
        $idp = new FakeIdp;
        $provider = app(Providers::class)->named();
        app(ShadowUsers::class)->link($provider, $idp->sub, $this->bob);

        $this->actingAs($this->bob)->from('/settings')->delete('/auth/link')
            ->assertRedirect(url('/settings'))->assertSessionMissing('error');

        $this->assertNull(app(ShadowUsers::class)->idOf($provider, $idp->sub));
        $this->post('/logout');
        $this->signIn($idp);
        $this->assertNotSame($this->bob->id, auth()->id());
    }

    /**
     * An identity someone else linked to Bob's account (in a session he left
     * open, say) keeps no way in once he disconnects it: every session it
     * signed in ends, in another browser as in this one.
     */
    #[Test]
    public function disconnecting_ends_every_session_the_identity_signed_in(): void
    {
        $idp = new FakeIdp;
        app(ShadowUsers::class)->link(app(Providers::class)->named(), $idp->sub, $this->bob);
        DB::table('sso_sessions')->insert(['provider' => 'default', 'sub' => 'someone-elses-sub', 'sid' => 'someone-elses-idp-session', 'session_id' => 'someone-elses-session', 'created_at' => now()]);
        $this->signIn($idp, ['sid' => 'another-browsers-idp-session']);
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->signIn($idp);

        $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->delete('/auth/link')->assertSessionMissing('error');

        $this->assertSame(['someone-elses-session'], DB::table('sso_sessions')->pluck('session_id')->all());
        $this->get('/private')->assertRedirect(route('login'));
    }

    /**
     * Pre-account takeover: whoever registered Bob's address before he came
     * may have connected their own SSO identity. A reset proves the mailbox
     * is Bob's, so every identity linked before it is disconnected and the
     * sessions it signed in end.
     *
     * @param  string|null  $subjectColumn  users.subject_column
     */
    #[Test]
    #[DataProvider('whereSubjectsAreKept')]
    public function a_password_reset_disconnects_the_users_identities_and_ends_the_sessions_they_signed_in(?string $subjectColumn): void
    {
        config(['lanyard-connect.users.subject_column' => $subjectColumn]);
        $idp = new FakeIdp;
        $provider = app(Providers::class)->named();
        app(ShadowUsers::class)->link($provider, $idp->sub, $this->bob);
        $this->signIn($idp);
        $this->assertAuthenticatedAs($this->bob);

        // As Breeze's and Fortify's resets do, once the new password is set.
        event(new PasswordReset($this->bob));

        $this->assertNull(app(ShadowUsers::class)->idOf($provider, $idp->sub));
        $this->get('/')->assertSee('Guest');
        $this->signIn($idp);
        $this->assertNotSame($this->bob->id, auth()->id());
    }

    /**
     * A reset on another user table's broker is about someone else, whatever
     * their ID: an admin with Bob's ID, even of a subclass of the app's user
     * model, leaves Bob's identity linked and his session signed in.
     *
     * @param  string|null  $subjectColumn  users.subject_column
     */
    #[Test]
    #[DataProvider('whereSubjectsAreKept')]
    public function a_password_reset_of_another_user_tables_user_with_the_same_id_leaves_the_users_identities_alone(?string $subjectColumn): void
    {
        config(['lanyard-connect.users.subject_column' => $subjectColumn]);
        // Bob's ID given outright: PostgreSQL's and MySQL's sequences don't roll back with the test.
        $admin = Admin::query()->forceCreate(['id' => $this->bob->id, 'email' => 'admin@example.com', 'password' => Hash::make('admins-password')]);
        $this->assertSame($this->bob->id, $admin->id);
        $idp = new FakeIdp;
        $provider = app(Providers::class)->named();
        app(ShadowUsers::class)->link($provider, $idp->sub, $this->bob);
        $this->signIn($idp);

        event(new PasswordReset($admin));

        $this->assertSame((string) $this->bob->id, (string) app(ShadowUsers::class)->idOf($provider, $idp->sub));
        $this->get('/')->assertSee('Signed in as '.$this->bob->id);
    }

    /** @return array<string, array{string|null}> */
    public static function whereSubjectsAreKept(): array
    {
        return ['sso_identities' => [null], 'users.subject_column' => ['sub']];
    }

    /**
     * @param  array<string, mixed>  $user
     * @param  list<string>  $linked  the providers the user is linked to
     */
    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    #[DataProvider('disconnectsThatLeaveNoWayToSignIn')]
    public function a_disconnect_that_would_leave_no_way_to_sign_in_is_refused(array $user, array $linked, string $disconnecting): void
    {
        $user = $this->linkedUser($user, $linked);

        $this->actingAs($user)->from('/settings')->delete("/auth/link/{$disconnecting}")
            ->assertRedirect(url('/settings'))->assertSessionHas('error', 'Disconnecting failed: you would have no way left to sign in.');

        $this->assertSame(count($linked), DB::table('sso_identities')->where('user_id', (string) $user->id)->count());
    }

    /** @return array<string, array{array<string, mixed>, list<string>, string}> */
    public static function disconnectsThatLeaveNoWayToSignIn(): array
    {
        return [
            'no password and no other identity' => [['email' => 'carol@example.com'], ['default'], 'default'],
            // company.com signs in through the default provider only.
            'a password at an SSO domain' => [['email' => 'carol@company.com', 'password' => 'a-hash'], ['default'], 'default'],
            'at an SSO domain, an identity of another provider' => [['email' => 'carol@company.com', 'password' => 'a-hash'], ['default', 'other'], 'default'],
        ];
    }

    /**
     * @param  array<string, mixed>  $user
     * @param  list<string>  $linked  the providers the user is linked to
     */
    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    #[DataProvider('disconnectsThatLeaveAWayToSignIn')]
    public function a_disconnect_that_leaves_a_way_to_sign_in_goes_ahead(array $user, array $linked, string $disconnecting): void
    {
        $user = $this->linkedUser($user, $linked);

        $this->actingAs($user)->from('/settings')->delete("/auth/link/{$disconnecting}")
            ->assertRedirect(url('/settings'))->assertSessionMissing('error');

        $this->assertNull(app(ShadowUsers::class)->idOf(app(Providers::class)->named($disconnecting), "{$disconnecting}-sub"));
        $this->assertSame(count($linked) - 1, DB::table('sso_identities')->where('user_id', (string) $user->id)->count());
    }

    /** @return array<string, array{array<string, mixed>, list<string>, string}> */
    public static function disconnectsThatLeaveAWayToSignIn(): array
    {
        return [
            'a password' => [['email' => 'carol@example.com', 'password' => 'a-hash'], ['default'], 'default'],
            'another identity' => [['email' => 'carol@example.com'], ['default', 'other'], 'default'],
            'at an SSO domain, the identity of another provider' => [['email' => 'carol@company.com'], ['default', 'other'], 'other'],
        ];
    }

    /**
     * A user linked to these providers, each as "<name>-sub", with
     * company.com an SSO domain of the default provider.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $providers
     */
    private function linkedUser(array $attributes, array $providers): User
    {
        config(['lanyard-connect.domains' => ['company.com' => 'default']]);
        new FakeIdp;
        new FakeIdp('other', 'https://other.example');
        $user = User::query()->create($attributes);

        foreach ($providers as $name) {
            app(ShadowUsers::class)->link(app(Providers::class)->named($name), "{$name}-sub", $user);
        }

        return $user;
    }
}
