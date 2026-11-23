<?php

namespace Lanyard\Laravel\Tests\Fixtures;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Passkey;

/**
 * laravel/passkeys 0.3's sign in and confirmation (PasskeyLoginController
 * and PasskeyConfirmationController, which Fortify's passkeys route to), in
 * their order, past the WebAuthn ceremony a test can't perform: VerifyPasskey
 * dispatches PasskeyVerified once the assertion checks out, then the guard
 * signs the key's person in, or the session marks the password confirmed.
 */
final class PasskeysAuth
{
    public function login(Request $request): RedirectResponse
    {
        $user = User::query()->where('email', $request->input('email'))->firstOrFail();

        PasskeyVerified::dispatch($user, self::passkey($request));

        // As the package's Passkeys::allowsLogin() turning the person away after their key checked out.
        if ($request->boolean('refused')) {
            throw ValidationException::withMessages(['email' => 'Unable to sign in with this account.']);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->intended('/dashboard');
    }

    public function confirm(Request $request): RedirectResponse
    {
        $user = $request->user();
        assert($user instanceof User);

        PasskeyVerified::dispatch($user, self::passkey($request));
        $request->session()->passwordConfirmed();

        return redirect()->intended('/dashboard');
    }

    /** As the package stores its credential: backupEligible is the key's report that it can be synced, missing from one that didn't say. */
    private static function passkey(Request $request): Passkey
    {
        return (new Passkey)->forceFill(['credential' => $request->has('backup_eligible') ? ['backupEligible' => $request->boolean('backup_eligible')] : []]);
    }
}
