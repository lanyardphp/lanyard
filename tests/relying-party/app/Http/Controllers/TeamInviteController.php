<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Models\TeamInvite;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Lanyard\Connect\Directory;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Inviting by email goes through the IdP, which knows who has an account
 * and never says. This app only keeps a hash of the link's token.
 */
class TeamInviteController
{
    public function store(Request $request, Team $team, Directory $directory): RedirectResponse
    {
        Gate::authorize('invite', $team);

        $email = $request->validate(['email' => ['required', 'string', 'email', 'max:254']])['email'];

        [$invite, $token] = TeamInvite::issue($team);

        try {
            $directory->invite($email, route('invites.show', $token));
        } catch (Throwable $e) {
            $invite->delete();
            Log::warning('The IdP did not take an invitation.', ['exception' => $e->getMessage()]);

            return back()->with('error', 'The invitation could not be sent. Try again later.');
        }

        return back()->with('status', "Invitation sent to {$email}.");
    }

    public function show(string $token): Response
    {
        $invite = TeamInvite::findOpen($token);

        return $invite === null
            ? response()->view('invites.gone', status: 404)
            : response()->view('invites.show', ['invite' => $invite, 'token' => $token]);
    }

    public function accept(Request $request, string $token): Response
    {
        $invite = TeamInvite::findOpen($token);

        if ($invite === null || ! $invite->acceptFor($request->user())) {
            return response()->view('invites.gone', status: 404);
        }

        return to_route('teams.show', $invite->team)->with('status', "You joined {$invite->team->name}.");
    }
}
