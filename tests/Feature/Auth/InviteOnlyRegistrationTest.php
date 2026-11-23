<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Lanyard\Directory\Invitations;
use Tests\TestCase;

/**
 * Registration is by invitation unless config/registration.php opens it: an
 * invitation link lets only the address it was sent to register, and an
 * allowed domain lets its own addresses register without one. It's checked
 * where accounts are made (CreateNewUser), so posting the form directly
 * gets no further than the page does.
 */
class InviteOnlyRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const string REFUSED = 'Registering here takes an invitation, under the address it was sent to.';

    private const string APP_INVITE = 'https://app.test/invites/1';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_by_default_the_page_says_registering_takes_an_invitation()
    {
        $this->get(route('register'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('auth/register')
            ->where('registration', ['open' => false, 'invited' => false, 'domains' => []]));
    }

    public function test_posting_the_form_without_an_invitation_makes_no_account()
    {
        $this->register('someone@example.com')->assertSessionHasErrors(['email' => self::REFUSED]);

        $this->assertSame(0, User::query()->count());
        Notification::assertNothingSent();
    }

    /** Refused before Keyring looks the address up, so the refusal says nothing about who has an account. */
    public function test_an_address_with_an_account_is_refused_like_any_other()
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $taken = $this->register('taken@example.com')->assertSessionHasErrors(['email' => self::REFUSED]);
        $free = $this->register('free@example.com')->assertSessionHasErrors(['email' => self::REFUSED]);

        $this->assertSame($free->headers->get('Location'), $taken->headers->get('Location'));
        $this->assertSame(1, User::query()->count());
        Notification::assertNothingSent();
    }

    public function test_an_invitation_lets_the_address_it_was_sent_to_register()
    {
        $this->get(app(Invitations::class)->link('Invited@Example.com', self::APP_INVITE))->assertRedirect(route('register'));

        $this->get(route('register'))->assertInertia(fn (Assert $page) => $page
            ->where('registration', ['open' => false, 'invited' => true, 'domains' => []]));

        $this->register('invited@example.com')
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', 'registration-received');

        $user = User::query()->sole();
        $this->assertSame('invited@example.com', $user->email);
        $this->assertFalse($user->hasVerifiedEmail());
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_an_invitation_is_only_for_the_address_it_was_sent_to()
    {
        $this->get(app(Invitations::class)->link('invited@example.com', self::APP_INVITE));

        $this->register('someone-else@example.com')->assertSessionHasErrors(['email' => self::REFUSED]);

        $this->assertSame(0, User::query()->count());
    }

    public function test_an_invitation_link_cant_be_changed_to_another_address()
    {
        $link = app(Invitations::class)->link('invited@example.com', self::APP_INVITE);
        $bent = str_replace($this->invitee($link), $this->invitee(app(Invitations::class)->link('someone-else@example.com', self::APP_INVITE)), $link);

        $this->assertNotSame($link, $bent);
        $this->get($bent)->assertForbidden();
    }

    public function test_the_address_cant_be_read_from_the_invitation_link_or_checked_against_it()
    {
        $link = app(Invitations::class)->link('invited@example.com', self::APP_INVITE);

        $this->assertStringNotContainsString('invited@example.com', urldecode($link));
        $this->assertStringNotContainsString(hash('sha256', 'invited@example.com'), $link);
    }

    public function test_an_invitation_keeps_working_once_a_new_oidc_secret_is_put_in_front()
    {
        $link = app(Invitations::class)->link('invited@example.com', self::APP_INVITE);
        config(['lanyard.secrets' => 'next:'.base64_encode(random_bytes(32)).','.config('lanyard.secrets')]);

        $this->get($link)->assertRedirect(route('register'));

        $this->register('invited@example.com')->assertSessionHasNoErrors();
    }

    public function test_an_opened_invitation_stops_working_when_its_link_expires()
    {
        $this->get(app(Invitations::class)->link('invited@example.com', self::APP_INVITE));

        $this->travel(Invitations::DAYS)->days();
        $this->travel(1)->second();

        $this->register('invited@example.com')->assertSessionHasErrors(['email' => self::REFUSED]);
        $this->get(route('register'))->assertInertia(fn (Assert $page) => $page->where('registration.invited', false));
        $this->assertSame(0, User::query()->count());
    }

    public function test_addresses_at_an_allowed_domain_can_register_without_an_invitation()
    {
        config(['registration.allowed_domains' => ['example.com']]);

        $this->get(route('register'))->assertInertia(fn (Assert $page) => $page
            ->where('registration', ['open' => false, 'invited' => false, 'domains' => ['example.com']]));

        $this->register('Someone@Example.com')->assertSessionHasNoErrors()->assertSessionHas('status', 'registration-received');

        foreach (['someone@sub.example.com', 'someone@example.com.evil.test', 'example.com@evil.test'] as $outside) {
            $this->register($outside)->assertSessionHasErrors(['email' => self::REFUSED]);
        }

        $this->assertSame(['someone@example.com'], User::query()->pluck('email')->all());
    }

    public function test_open_registration_lets_anyone_register()
    {
        config(['registration.mode' => 'open']);

        $this->get(route('register'))->assertInertia(fn (Assert $page) => $page
            ->where('registration', ['open' => true, 'invited' => false, 'domains' => []]));

        $this->register('someone@example.com')->assertSessionHasNoErrors()->assertSessionHas('status', 'registration-received');
        $this->assertSame(1, User::query()->count());
    }

    public function test_a_mode_it_doesnt_know_keeps_registration_by_invitation()
    {
        config(['registration.mode' => 'opne']);

        $this->get(route('register'))->assertInertia(fn (Assert $page) => $page->where('registration.open', false));
        $this->register('someone@example.com')->assertSessionHasErrors(['email' => self::REFUSED]);
        $this->assertSame(0, User::query()->count());
    }

    /** The invited address as the link names it. */
    private function invitee(string $link): string
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

        return $query['invitee'];
    }

    private function register(string $email): TestResponse
    {
        return $this->post(route('register.store'), [
            'name' => 'New Person',
            'email' => $email,
            'password' => 'a-long-new-passphrase',
            'password_confirmation' => 'a-long-new-passphrase',
        ]);
    }
}
