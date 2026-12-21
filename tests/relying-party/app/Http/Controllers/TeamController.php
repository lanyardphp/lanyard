<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Lanyard\Connect\Directory;
use Throwable;

class TeamController
{
    public function index(Request $request): View
    {
        return view('teams.index', ['teams' => $request->user()->teams()->orderBy('name')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $team = Team::query()->create($request->validate(['name' => ['required', 'string', 'max:100']]));
        $team->members()->attach($request->user());

        return to_route('teams.show', $team);
    }

    public function show(Team $team, Directory $directory): View
    {
        Gate::authorize('view', $team);

        $members = $team->members()->orderBy('team_user.created_at')->get();

        try {
            $people = $directory->people($members->map(fn (User $member) => $member->sub)->all());
        } catch (Throwable $e) {
            Log::warning('The directory could not be reached.', ['exception' => $e->getMessage()]);
            $people = null;
        }

        return view('teams.show', ['team' => $team, 'members' => $members, 'people' => $people]);
    }
}
