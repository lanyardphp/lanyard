<?php

namespace Lanyard\Laravel\Tests\Fixtures;

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A host's own sign in, sign out and password confirmation, as Breeze 2.4's
 * Blade stack has them (AuthenticatedSessionController,
 * ConfirmablePasswordController), plus the two sign outs Breeze lacks:
 * Auth::logoutCurrentDevice() and Auth::logoutOtherDevices().
 */
final class BreezeAuth
{
    public function login(Request $request): RedirectResponse
    {
        if (! Auth::attempt($request->only('email', 'password'), $request->boolean('remember'))) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        $request->session()->regenerate();

        return redirect()->intended('/dashboard');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    public function logoutCurrentDevice(Request $request): RedirectResponse
    {
        Auth::guard('web')->logoutCurrentDevice();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    public function logoutOtherDevices(Request $request): RedirectResponse
    {
        Auth::logoutOtherDevices((string) $request->input('password'));

        return redirect('/dashboard');
    }

    /** With PHP's time(), as Breeze's does: Laravel's test time doesn't move it. */
    public function confirmPassword(Request $request): RedirectResponse
    {
        if (! Auth::guard('web')->validate(['email' => $request->user()?->getAttribute('email'), 'password' => $request->input('password')])) {
            throw ValidationException::withMessages(['password' => 'The provided password is incorrect.']);
        }

        $request->session()->put('auth.password_confirmed_at', time());

        return redirect()->intended('/dashboard');
    }

    /** A reset link's new password, through Laravel's broker; the host fires PasswordReset, as Breeze's NewPasswordController does. */
    public function resetPassword(Request $request): RedirectResponse
    {
        $status = Password::reset($request->only('email', 'password', 'password_confirmation', 'token'), function (User $user) use ($request) {
            $user->forceFill(['password' => (string) $request->input('password'), 'remember_token' => Str::random(60)])->save();

            event(new PasswordReset($user));
        });

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => $status]);
        }

        return redirect('/login');
    }
}
