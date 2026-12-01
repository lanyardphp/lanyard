@extends('layout')

@section('content')
    <div class="card">
        <h2>Join {{ $invite->team->name }}?</h2>
        <p>You were invited to this team in {{ config('app.name') }}.</p>
        <form method="post" action="{{ route('invites.accept', $token) }}">
            @csrf
            <button type="submit">Join {{ $invite->team->name }}</button>
        </form>
    </div>
@endsection
