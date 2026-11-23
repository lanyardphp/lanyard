<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Password;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;

/**
 * A password reset the host's way (a link's token through Laravel's broker,
 * then Laravel's PasswordReset, as Breeze's and Fortify's resets fire it)
 * reaches an app with a stream as a password update.
 */
final class PasswordResetHookTest extends TestCase
{
    use SignsIn;

    public function test_a_password_reset_is_a_password_update(): void
    {
        $user = User::fixture();
        $this->streamedAppFor($user);

        $this->post('/reset-password', [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ])->assertRedirect('/login');

        $this->assertSame([['password', 'update']], $this->credentialChanges());
    }
}
