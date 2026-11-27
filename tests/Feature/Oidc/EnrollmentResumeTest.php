<?php

namespace Tests\Feature\Oidc;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Keyring\Enums\Assurance;
use Keyring\Testing\VirtualAuthenticator;
use Lanyard\Clients\Clients;
use Lanyard\Directory\Contracts\Invitations as InvitationsContract;
use Lanyard\Directory\Invitations;

/**
 * Everyone needs a second factor, so someone without one who arrives on
 * /oauth/authorize, or on an invitation link, is sent to add one first.
 * Keyring's answer to adding a sign-in method says where they were going
 * ("continue"), once: the page Keyring sent them away from, or an
 * invitation they opened before registering, which Lanyard kept.
 */
class EnrollmentResumeTest extends OidcTestCase
{
    private const string APP_INVITE = 'http://a.test/invites/x';

    /** What a browser sends with a page it navigates to: Keyring keeps only those to carry on to. */
    private const array NAVIGATION = ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'];

    public function test_adding_a_second_factor_carries_on_with_the_authorize_request()
    {
        $url = $this->authorizeUrl();

        $this->asPasswordOnly()->get($url, self::NAVIGATION)->assertRedirect('/settings/security');

        $continue = $this->addAuthenticatorApp()->assertOk()->json('continue');

        $this->assertSameUrl(url($url), $continue);
        $this->assertSame('the-state', $this->redirectQuery($this->get($continue))['state']);
    }

    /**
     * A minimum level, not only acr_values, sends someone without a second
     * factor to add one, and on to the authorize request. The request is
     * left out of keyring.enrolled here, which would send them first, so
     * the client's minimum is what does.
     */
    public function test_a_clients_minimum_level_sends_someone_without_a_second_factor_to_add_one_and_back()
    {
        config(['keyring.enrollment_except' => [...config('keyring.enrollment_except'), 'lanyard.authorize']]);
        $url = $this->authorizeUrl();
        $this->assertArrayHasKey('code', $this->redirectQuery($this->asPasswordOnly()->get($url, self::NAVIGATION)), 'Without the minimum, the password is enough.');

        app(Clients::class)->setMinimumAcr($this->client, 'aal2', null);
        $url = $this->authorizeUrl();

        $this->asPasswordOnly()->get($url, self::NAVIGATION)->assertRedirect('/settings/security')->assertSessionHas('status', 'enroll-first');
        $continue = $this->addAuthenticatorApp()->assertOk()->json('continue');

        $this->assertSameUrl(url($url), $continue);
        $this->assertSame('aal2', $this->verify($this->exchange($this->redirectQuery($this->get($continue))['code'])->json('id_token'))['acr']);
    }

    public function test_carrying_on_is_offered_once()
    {
        $this->asPasswordOnly()->get($this->authorizeUrl(), self::NAVIGATION);
        $this->addAuthenticatorApp()->assertJsonStructure(['continue']);

        $key = new VirtualAuthenticator(origin: config('app.url'));
        $options = $this->postJson(route('keyring.authenticators.store', 'passkey'))->json('enrollment.options');

        $this->postJson(route('keyring.authenticators.confirm', 'passkey'), ['credential' => $key->register($options)])
            ->assertOk()
            ->assertJsonMissingPath('continue');
    }

    public function test_a_silent_authorize_request_is_answered_and_not_carried_on_to()
    {
        $this->asPasswordOnly()->get($this->authorizeUrl(['prompt' => 'none']), self::NAVIGATION);

        $this->addAuthenticatorApp()->assertOk()->assertJsonMissingPath('continue');
    }

    /** Keyring's rule since 0.3: any page of the app's own it sent someone away from. Lanyard keeps out only prompt=none. */
    public function test_other_pages_are_carried_on_to_as_keyring_does()
    {
        $this->asPasswordOnly()->get(route('dashboard'), self::NAVIGATION)->assertRedirect('/settings/security');

        $this->assertSame(route('dashboard'), $this->addAuthenticatorApp()->assertOk()->json('continue'));
    }

    public function test_an_invitation_opened_without_a_second_factor_is_carried_on_to()
    {
        $link = app(Invitations::class)->link('someone@example.test', self::APP_INVITE);

        $this->asPasswordOnly()->get($link, self::NAVIGATION)->assertRedirect('/settings/security');

        $continue = $this->addAuthenticatorApp()->json('continue');

        $this->assertSameUrl($link, $continue);
        $this->get($continue)->assertRedirect(self::APP_INVITE);
    }

    public function test_an_invitation_followed_after_signing_in_is_not_carried_on_to_again()
    {
        $link = app(Invitations::class)->link('alice@example.test', self::APP_INVITE);

        $this->get($link)->assertRedirect(route('register'));
        $this->actingAs($this->user)->verifiedWith($this->totp)->freshAt(now());
        $this->get($link)->assertRedirect(self::APP_INVITE);

        $key = new VirtualAuthenticator(origin: config('app.url'));
        $options = $this->postJson(route('keyring.authenticators.store', 'passkey'))->json('enrollment.options');

        $this->postJson(route('keyring.authenticators.confirm', 'passkey'), ['credential' => $key->register($options)])
            ->assertOk()
            ->assertJsonMissingPath('continue');
    }

    /**
     * Registering, verifying the address and signing in each send the browser
     * somewhere else on the way, so the invitation is kept from the moment
     * its link is opened.
     */
    public function test_registering_from_an_invitation_carries_on_to_it_after_adding_a_second_factor()
    {
        Notification::fake();
        $link = app(Invitations::class)->link('new@example.test', self::APP_INVITE);

        $this->get($link)->assertRedirect(route('register'));
        $this->post(route('register.store'), [
            'name' => 'New Person',
            'email' => 'new@example.test',
            'password' => 'a-long-new-passphrase',
            'password_confirmation' => 'a-long-new-passphrase',
        ])->assertSessionHas('status', 'registration-received');

        $newcomer = User::query()->where('email', 'new@example.test')->sole();
        $this->get($this->verificationLink($newcomer))->assertRedirect(route('login'));
        $this->post(route('login.store'), ['email' => 'new@example.test', 'password' => 'a-long-new-passphrase'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($newcomer);

        $this->get(route('dashboard'), self::NAVIGATION)->assertRedirect('/settings/security');
        $continue = $this->addAuthenticatorApp()->assertOk()->json('continue');

        $this->assertSameUrl($link, $continue);
        $this->get($continue)->assertRedirect(self::APP_INVITE);
    }

    /** On a shared browser: a guest opened an invitation and left it, then someone else signs in. */
    public function test_an_invitation_a_guest_opened_is_not_carried_on_to_for_someone_else()
    {
        $this->get(app(Invitations::class)->link('new@example.test', self::APP_INVITE))->assertRedirect(route('register'));
        $someoneElse = User::factory()->create();

        $this->post(route('login.store'), ['email' => $someoneElse->email, 'password' => 'password'])->assertRedirect(config('keyring.home'));

        $this->assertAuthenticatedAs($someoneElse);
        $this->assertNull(session('lanyard.continuation'));
        $this->assertNull(session('lanyard.directory.invitation'));
        $this->assertNull(session('url.intended'));

        $this->get(route('dashboard'), self::NAVIGATION)->assertRedirect('/settings/security');
        $this->assertSame(route('dashboard'), $this->addAuthenticatorApp()->assertOk()->json('continue'));
    }

    public function test_the_invitee_signing_in_keeps_their_invitation()
    {
        $invitee = User::factory()->create(['email' => 'new@example.test']);
        $link = app(Invitations::class)->link('new@example.test', self::APP_INVITE);
        $this->get($link)->assertRedirect(route('register'));

        $login = $this->post(route('login.store'), ['email' => 'new@example.test', 'password' => 'password']);

        $this->assertAuthenticatedAs($invitee);
        $this->assertSameUrl($link, $login->headers->get('Location'));
        $this->assertSameUrl($link, session('lanyard.continuation'));
        $this->assertTrue(app(InvitationsContract::class)->holdsInvitationFor(session()->driver(), 'new@example.test'));
    }

    /** Signed in a moment ago with only a password, in a browser of their own. */
    private function asPasswordOnly(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->actingAs(User::factory()->create())->withAssurance(Assurance::AAL1);
    }

    /**
     * The starter takes a code only in its own 30 seconds, so the clock
     * stands still: a code made at the end of a step would fail in the next.
     */
    private function addAuthenticatorApp(): TestResponse
    {
        $this->freezeSecond();
        $secret = $this->postJson(route('keyring.authenticators.store', 'totp'))->assertOk()->json('enrollment.secret');

        return $this->postJson(route('keyring.authenticators.confirm', 'totp'), ['code' => $this->totpCode($secret)]);
    }

    /** The same URL, whatever order its query parameters are in. */
    private function assertSameUrl(string $expected, mixed $actual): void
    {
        $this->assertIsString($actual);
        $this->assertSame(Str::before($expected, '?'), Str::before($actual, '?'));
        $this->assertSame($this->sortedQuery($expected), $this->sortedQuery($actual));
    }

    /** @return array<mixed> */
    private function sortedQuery(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        ksort($query);

        return $query;
    }

    private function verificationLink(User $user): string
    {
        $link = '';

        Notification::assertSentTo($user, VerifyEmail::class, function (VerifyEmail $notification) use ($user, &$link) {
            $link = $notification->toMail($user)->actionUrl;

            return true;
        });

        return $link;
    }
}
