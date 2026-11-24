@extends('layout')

@section('content')
    <div class="card">
        <h2>{{ $team->name }}</h2>
        @if ($people === null)
            <p class="error">The directory can't be reached right now, so names are missing.</p>
        @endif
        <table data-testid="members">
            <thead><tr><th>Member</th><th>Email</th></tr></thead>
            <tbody>
            @foreach ($members as $member)
                <tr>
                    <td>{{ $people[$member->sub]['name'] ?? 'Not visible to this app' }}@if ($member->is(auth()->user())) (you)@endif</td>
                    <td>{{ $people[$member->sub]['email'] ?? '' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>

    <div class="card">
        <h2>Invite someone</h2>
        <p>The identity provider emails them a link. This app doesn't keep the address, and isn't told whether it has an account.</p>
        <form method="post" action="{{ route('teams.invites.store', $team) }}">
            @csrf
            <label>Email address <input type="email" name="email" required maxlength="254"></label>
            <button type="submit">Send invitation</button>
        </form>
        @error('email')<p class="error">{{ $message }}</p>@enderror
    </div>
@endsection
