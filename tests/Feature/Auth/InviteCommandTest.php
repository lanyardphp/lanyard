<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * How the first person gets an account on a fresh install, where nobody can
 * invite them yet (registration takes an invitation): `php artisan invite`
 * prints the invitation link for their address, from the shell, so
 * registration never has to open to everyone for it. Anyone after them the
 * same way, or invited from an app through the directory.
 */
class InviteCommandTest extends TestCase
{
    use RefreshDatabase;

    private const string REFUSED = 'Registering here takes an invitation, under the address it was sent to.';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_the_printed_link_lets_that_address_register()
    {
        $this->get($this->invite('First@Example.com'))->assertRedirect(route('register'));

        $this->register('first@example.com')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'registration-received');

        $user = User::query()->sole();
        $this->assertSame('first@example.com', $user->email);
        $this->assertFalse($user->hasVerifiedEmail());
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_only_that_address()
    {
        $this->get($this->invite('first@example.com'));

        $this->register('someone-else@example.com')->assertSessionHasErrors(['email' => self::REFUSED]);

        $this->assertSame(0, User::query()->count());
    }

    public function test_after_signing_in_the_link_carries_on_to_the_dashboard()
    {
        parse_str((string) parse_url($this->invite('first@example.com'), PHP_URL_QUERY), $query);

        $this->assertSame(route('dashboard'), $query['to']);
    }

    public function test_it_takes_an_email_address()
    {
        $this->assertSame(1, Artisan::call('invite', ['email' => 'first']));

        $this->assertStringNotContainsString('http', Artisan::output());
    }

    /** The link the command prints. */
    private function invite(string $email): string
    {
        $this->assertSame(0, Artisan::call('invite', ['email' => $email]));
        $this->assertSame(1, preg_match('~https?://\S+~', Artisan::output(), $link));

        return $link[0];
    }

    private function register(string $email): TestResponse
    {
        return $this->post(route('register.store'), [
            'name' => 'First Person',
            'email' => $email,
            'password' => 'a-long-new-passphrase',
            'password_confirmation' => 'a-long-new-passphrase',
        ]);
    }
}
