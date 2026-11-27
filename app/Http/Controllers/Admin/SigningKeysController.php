<?php

namespace App\Http\Controllers\Admin;

use App\Admin\ConsoleAuthorizer;
use App\Http\Controllers\Controller;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Lanyard\Admin\Ability;
use Lanyard\Http\Controllers\JwksController;
use Lanyard\Models\SigningKey;
use Lanyard\Signing\SigningKeys;
use Lanyard\Signing\SigningKeyState;

/**
 * The console's signing keys: each key in the JWKS with its state. An owner
 * rotates them (the next key, already published, signs from then on) and
 * revokes a retired one; the current and next keys are revoked from the
 * shell (lanyard:keys:revoke), where a leak is handled. A rotation waits
 * until the next key has been published for as long as relying parties may
 * cache the JWKS, so none of them rejects tokens it signs.
 *
 * @internal
 */
final class SigningKeysController extends Controller
{
    public function __construct(private readonly SigningKeys $keys) {}

    public function index(Request $request, ConsoleAuthorizer $authorizer): Response
    {
        return Inertia::render('admin/keys', [
            'keys' => $this->keys->published()->values()->map(fn (SigningKey $key) => [
                'kid' => $key->kid,
                'state' => $key->state->value,
                'retiredAt' => $key->retired_at?->toIso8601String(),
            ]),
            'canManage' => $authorizer->allows((string) $request->user()->getAuthIdentifier(), Ability::ManageSigningKeys),
        ]);
    }

    public function rotate(Request $request): RedirectResponse
    {
        $next = SigningKey::query()->where('state', SigningKeyState::Next)->first();
        $safeAt = $next?->created_at->addSeconds(JwksController::MAX_AGE_SECONDS);

        if ($safeAt?->isFuture()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => sprintf(
                'Not rotated: the next key was published %s, and relying parties may keep the key set they have for an hour. Rotate again in %s.',
                $next->created_at->diffForHumans(),
                now()->diffForHumans($safeAt, CarbonInterface::DIFF_ABSOLUTE, parts: 2),
            )]);

            return to_route('admin.keys');
        }

        $this->keys->rotate((string) $request->user()->getAuthIdentifier());

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Rotated. The key that was next signs from now on.']);

        return to_route('admin.keys');
    }

    public function revoke(Request $request, string $kid): RedirectResponse
    {
        $key = SigningKey::query()->where('state', SigningKeyState::Retired)->findOrFail($kid);

        $this->keys->revoke($key->kid, (string) $request->user()->getAuthIdentifier());

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Revoked. The key is no longer published.']);

        return to_route('admin.keys');
    }
}
