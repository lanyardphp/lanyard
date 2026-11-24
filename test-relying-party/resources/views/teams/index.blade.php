@extends('layout')

@section('content')
    <div class="card">
        <h2>Your teams</h2>
        @forelse ($teams as $team)
            <p><a href="{{ route('teams.show', $team) }}">{{ $team->name }}</a></p>
        @empty
            <p>You aren't in a team yet.</p>
        @endforelse
    </div>

    <div class="card">
        <h2>New team</h2>
        <form method="post" action="{{ route('teams.store') }}">
            @csrf
            <label>Name <input type="text" name="name" required maxlength="100"></label>
            <button type="submit">Create team</button>
        </form>
    </div>
@endsection
