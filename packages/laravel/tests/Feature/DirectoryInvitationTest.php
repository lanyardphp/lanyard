<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Routing\Router;
use Lanyard\Directory\DirectoryServiceProvider;
use Lanyard\Directory\Invitations;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\TestCase;

/**
 * lanyard/directory on plain Laravel: an invitation a guest opened in this
 * browser carries on only for the invitee, when they sign in through the
 * host's own form, which ends in redirect()->intended() as Breeze's does.
 */
final class DirectoryInvitationTest extends TestCase
{
    private const string APP_INVITE = 'https://shop.example/invites/1';

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), DirectoryServiceProvider::class];
    }

    /** @param  Router  $router */
    protected function defineWebRoutes($router): void
    {
        parent::defineWebRoutes($router);

        $router->get('/register', fn () => 'the registration form')->middleware('guest')->name('register');
    }

    public function test_someone_else_signing_in_leaves_the_invitation_behind(): void
    {
        $someoneElse = User::fixture('Bob');
        $this->get(app(Invitations::class)->link('invitee@example.test', self::APP_INVITE))->assertRedirect('/register');

        $this->post('/login', ['email' => $someoneElse->email, 'password' => 'password'])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($someoneElse);
        $this->assertNull(session('lanyard.continuation'));
        $this->assertNull(session('lanyard.directory.invitation'));
        $this->assertNull(session('url.intended'));
    }

    public function test_the_invitee_signing_in_carries_on_with_the_invitation(): void
    {
        $invitee = User::fixture('Ada');
        $this->get(app(Invitations::class)->link($invitee->email, self::APP_INVITE))->assertRedirect('/register');
        $link = session('url.intended');
        $this->assertIsString($link);

        $this->post('/login', ['email' => $invitee->email, 'password' => 'password'])->assertRedirect($link);

        $this->assertAuthenticatedAs($invitee);
        $this->assertSame($link, session('lanyard.continuation'));
        $this->assertTrue(app(Invitations::class)->holdsInvitationFor(session()->driver(), $invitee->email));
        $this->get($link)->assertRedirect(self::APP_INVITE);
    }
}
