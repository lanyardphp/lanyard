<?php

namespace Lanyard\Laravel\Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Lanyard\Laravel\Proof;
use Lanyard\Laravel\Proofs;

/**
 * A host's own second factor and security keys, told to Lanyard through
 * Proofs as a host would: a code (CODE) asked for at sign in and on its
 * aal2 confirmation, beside the password, and a key sign in and
 * confirmation that record what the host's WebAuthn check reported, in the
 * password's place.
 */
final class OwnFactors
{
    public const string CODE = '123456';

    /** The password, then the code, then the sign in: the code is held for it. */
    public function loginWithCode(Request $request, Proofs $proofs): RedirectResponse
    {
        $guard = Auth::guard('web');

        if (! $guard->validate($request->only('email', 'password')) || $request->input('code') !== self::CODE) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        $user = $guard->getLastAttempted();
        assert($user instanceof Authenticatable);

        $proofs->record($user, Proof::oneTimeCode());
        $guard->login($user);
        $request->session()->regenerate();

        return redirect()->intended('/dashboard');
    }

    /** aal2's step-up: the password and the code, at that moment. Like Breeze, it writes PHP's time(). */
    public function confirmWithCode(Request $request, Proofs $proofs): RedirectResponse
    {
        $user = $request->user();
        assert($user instanceof User);

        if (! Auth::guard('web')->validate(['email' => $user->email, 'password' => $request->input('password')]) || $request->input('code') !== self::CODE) {
            throw ValidationException::withMessages(['password' => 'The provided password or code is incorrect.']);
        }

        $request->session()->put('auth.password_confirmed_at', time());
        $proofs->record($user, Proof::oneTimeCode());

        return redirect()->intended('/dashboard');
    }

    /** aal2's step-up with a key the host checked itself: no password, and it marks none confirmed. */
    public function confirmWithKey(Request $request, Proofs $proofs): RedirectResponse
    {
        $user = $request->user();
        assert($user instanceof User);

        $proofs->recordInsteadOfPassword($user, Proof::passkey(deviceBound: true));

        return redirect()->intended('/dashboard');
    }

    /** A security key or passkey the host checked itself: no password. */
    public function loginWithKey(Request $request, Proofs $proofs): RedirectResponse
    {
        $user = User::query()->where('email', $request->input('email'))->firstOrFail();

        $proofs->recordInsteadOfPassword($user, Proof::passkey(deviceBound: $request->boolean('device_bound'), attested: $request->boolean('attested')));
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->intended('/dashboard');
    }
}
