<?php

namespace Lanyard\Directory\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Lanyard\Directory\Contracts\Invitations as InvitationsContract;
use Lanyard\Directory\Invitations;
use Lanyard\Directory\Tests\Fixtures\User;
use Lanyard\Directory\Tests\TestCase;
use Lanyard\Directory\Tests\UsesTheDirectory;
use Lanyard\Http\Continuation;
use Lanyard\Testing\FakeHost;

/**
 * An invitation link: signed, naming the address only by its MAC, sending a
 * guest to the host's registration with the invitation kept for it to ask
 * about, and someone signed in on to the app.
 */
final class InvitationsTest extends TestCase
{
    use UsesTheDirectory;

    private const string APP_INVITE = 'https://shop.example/invites/1';

    public function test_the_link_only_works_signed(): void
    {
        $this->asGuest()->get(route('lanyard.directory.invitation', ['to' => 'https://evil.example/']))->assertForbidden();

        $link = app(Invitations::class)->link('ada@example.test', self::APP_INVITE);
        $this->get(str_replace(urlencode(self::APP_INVITE), urlencode('https://evil.example/'), $link))->assertForbidden();
    }

    public function test_the_signed_link_stays_out_of_other_origins_referer(): void
    {
        $link = app(Invitations::class)->link('ada@example.test', self::APP_INVITE);

        foreach (['opened' => $this->asGuest()->get($link), 'refused' => $this->get(route('lanyard.directory.invitation'))] as $what => $response) {
            $this->assertSame('same-origin', $response->headers->get('Referrer-Policy'), $what);
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), $what);
        }
    }

    public function test_a_guest_registers_first_and_comes_back_to_the_link(): void
    {
        $link = app(Invitations::class)->link('ada@example.test', self::APP_INVITE);

        $this->asGuest()->get($link)->assertRedirect(route('register'));

        $this->assertSame(self::asRequested($link), session('url.intended'));
        $this->assertSame(self::asRequested($link), Continuation::pull($this->requestWithThisSession()));
    }

    public function test_the_registration_route_is_the_hosts_to_name(): void
    {
        $this->app['router']->get('sign-up', fn () => 'Sign up')->middleware('web')->name('sign-up');
        $this->app['router']->getRoutes()->refreshNameLookups();
        config(['lanyard-directory.registration_route' => 'sign-up']);

        $this->asGuest()->get(app(Invitations::class)->link('ada@example.test', self::APP_INVITE))->assertRedirect(route('sign-up'));
    }

    public function test_someone_signed_in_carries_on_to_the_app(): void
    {
        $link = app(Invitations::class)->link('ada@example.test', self::APP_INVITE);

        $this->inABrowserOf(User::fixture('Ada', 'ada@example.test'));

        // From a host page's XHR: a full page load, then on to the app.
        $this->get($link, ['X-Inertia' => 'true'])->assertStatus(409)->assertHeader('X-Inertia-Location', self::asRequested($link));
        $this->get($link)->assertRedirect(self::APP_INVITE);
    }

    public function test_an_opened_link_holds_an_invitation_for_its_own_address_only(): void
    {
        $invitations = app(InvitationsContract::class);

        $this->asGuest();
        $this->assertFalse($invitations->holdsInvitation($this->requestWithThisSession()));

        $this->get(app(Invitations::class)->link('Invited@Example.test', self::APP_INVITE));

        $request = $this->requestWithThisSession();
        $this->assertTrue($invitations->holdsInvitation($request));
        $this->assertTrue($invitations->holdsInvitationFor($request, 'invited@example.test'));
        $this->assertTrue($invitations->holdsInvitationFor($request, ' INVITED@example.TEST '));
        $this->assertFalse($invitations->holdsInvitationFor($request, 'someone-else@example.test'));
    }

    public function test_a_link_cant_be_changed_to_another_address(): void
    {
        $link = app(Invitations::class)->link('invited@example.test', self::APP_INVITE);
        $bent = str_replace($this->invitee($link), $this->invitee(app(Invitations::class)->link('someone-else@example.test', self::APP_INVITE)), $link);

        $this->assertNotSame($link, $bent);
        $this->asGuest()->get($bent)->assertForbidden();
    }

    public function test_the_address_cant_be_read_from_the_link_or_checked_against_it(): void
    {
        $link = app(Invitations::class)->link('invited@example.test', self::APP_INVITE);

        $this->assertStringNotContainsString('invited@example.test', urldecode($link));
        $this->assertStringNotContainsString(hash('sha256', 'invited@example.test'), $link);
    }

    public function test_an_invitation_keeps_working_once_a_new_secret_is_put_in_front(): void
    {
        $link = app(Invitations::class)->link('invited@example.test', self::APP_INVITE);
        config(['lanyard.secrets' => 'next:'.base64_encode(random_bytes(32)).','.config('lanyard.secrets')]);

        $this->asGuest()->get($link)->assertRedirect(route('register'));

        $this->assertTrue(app(InvitationsContract::class)->holdsInvitationFor($this->requestWithThisSession(), 'invited@example.test'));
    }

    public function test_an_opened_invitation_is_no_longer_held_once_its_link_expires(): void
    {
        $this->asGuest()->get(app(Invitations::class)->link('invited@example.test', self::APP_INVITE));

        $this->travel(Invitations::DAYS)->days();
        $this->travel(1)->second();

        $request = $this->requestWithThisSession();
        $this->assertFalse(app(InvitationsContract::class)->holdsInvitation($request));
        $this->assertFalse(app(InvitationsContract::class)->holdsInvitationFor($request, 'invited@example.test'));
    }

    /** Its expiry and the check on it read Laravel's clock, as the starter's test clock runs it: ahead, by a test-now closure. */
    public function test_an_invitation_made_on_a_clock_running_ahead_opens_and_is_held(): void
    {
        CarbonImmutable::setTestNow(fn (CarbonImmutable $now) => $now->addYears(5));

        $this->asGuest()->get(app(Invitations::class)->link('invited@example.test', self::APP_INVITE))->assertRedirect(route('register'));

        $this->assertTrue(app(InvitationsContract::class)->holdsInvitationFor($this->requestWithThisSession(), 'invited@example.test'));
    }

    /** On a shared browser: a guest opened an invitation and left it, then someone else signs in. */
    public function test_someone_else_signing_in_leaves_the_invitation_behind(): void
    {
        $this->asGuest()->get(app(Invitations::class)->link('invited@example.test', self::APP_INVITE))->assertRedirect(route('register'));

        app(FakeHost::class)->signIn(User::fixture('Bob', 'bob@example.test'));

        $this->assertNull(session('lanyard.continuation'));
        $this->assertNull(session('lanyard.directory.invitation'));
        $this->assertNull(session('url.intended'));
        $this->assertSame(url('/home'), redirect()->intended('/home')->getTargetUrl());
    }

    public function test_someone_else_keeps_an_intended_page_of_their_own(): void
    {
        $this->asGuest()->get(app(Invitations::class)->link('invited@example.test', self::APP_INVITE));
        session()->put('url.intended', url('/settings'));

        app(FakeHost::class)->signIn(User::fixture('Bob', 'bob@example.test'));

        $this->assertNull(session('lanyard.continuation'));
        $this->assertNull(session('lanyard.directory.invitation'));
        $this->assertSame(url('/settings'), session('url.intended'));
    }

    public function test_the_invitee_signing_in_keeps_the_invitation(): void
    {
        $link = app(Invitations::class)->link('Ada@Example.test', self::APP_INVITE);
        $this->asGuest()->get($link);

        app(FakeHost::class)->signIn(User::fixture('Ada', 'ada@example.test'));

        $this->assertTrue(app(InvitationsContract::class)->holdsInvitationFor($this->app['session.store'], 'ada@example.test'));
        $this->assertSame(self::asRequested($link), session('url.intended'));
        $this->assertSame(self::asRequested($link), Continuation::pull($this->requestWithThisSession()));
    }

    /** The invitation is for Lanyard's guard (lanyard.guard) to carry on with. */
    public function test_a_sign_in_with_another_guard_leaves_the_invitation_alone(): void
    {
        config(['auth.guards.admin' => ['driver' => 'session', 'provider' => 'users']]);
        $link = app(Invitations::class)->link('invited@example.test', self::APP_INVITE);
        $this->asGuest()->get($link);

        auth()->guard('admin')->login(User::fixture('Bob', 'bob@example.test'));

        $this->assertTrue(app(InvitationsContract::class)->holdsInvitationFor($this->requestWithThisSession(), 'invited@example.test'));
        $this->assertSame(self::asRequested($link), session('url.intended'));
        $this->assertSame(self::asRequested($link), Continuation::pull($this->requestWithThisSession()));
    }

    public function test_the_link_is_on_the_route_its_name_says(): void
    {
        $this->assertStringStartsWith('https://idp.example/oidc/invitations/continue?', app(Invitations::class)->link('ada@example.test', self::APP_INVITE));
    }

    /** The URL as the request for it names itself: its query sorted. */
    private static function asRequested(string $url): string
    {
        return Request::create($url)->fullUrl();
    }

    /** A request carrying the session the test's browser has now, as the host's registration would get it. */
    private function requestWithThisSession(): Request
    {
        $request = Request::create('/register');
        $request->setLaravelSession($this->app['session.store']);

        return $request;
    }

    /** The invited address as the link names it. */
    private function invitee(string $link): string
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

        return is_string($query['invitee'] ?? null) ? $query['invitee'] : '';
    }
}
