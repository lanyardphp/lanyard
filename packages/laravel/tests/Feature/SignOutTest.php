<?php

namespace Lanyard\Laravel\Tests\Feature;

use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Signing out ends this browser's IdP session: its tokens are revoked and
 * each app it signed in to gets one logout token with its sid. The
 * person's other browser stays signed in, at the host and at the apps.
 */
final class SignOutTest extends TestCase
{
    use SignsIn;

    /** @return array<string, array{string}> */
    public static function signOuts(): array
    {
        return [
            'Auth::logout(), as Breeze signs out' => ['/logout'],
            'Auth::logoutCurrentDevice()' => ['/logout-current-device'],
        ];
    }

    #[DataProvider('signOuts')]
    public function test_signing_out_ends_this_browsers_idp_session_and_no_other(string $signOut): void
    {
        $user = User::fixture();
        [$app, $otherApp] = [$this->registerApp('app'), $this->registerApp('other-app')];

        $this->signIn($user);
        $here = [$this->signInTo($app), $this->signInTo($otherApp)];
        $this->inBrowser('other');
        $this->signIn($user);
        $there = [$this->signInTo($app)];
        $this->inBrowser('first');

        $this->post($signOut)->assertRedirect('/');

        $this->assertEnded($here);
        $this->assertLive($there);
        $this->assertGuest();
        $this->inBrowser('other')->get('/dashboard')->assertOk();
    }
}
