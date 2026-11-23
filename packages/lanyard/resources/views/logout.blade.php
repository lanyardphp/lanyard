@extends('lanyard::layout')

@section('title', 'Sign out')

@section('content')
    <h1>Sign out?</h1>
    <p>
        @if ($client)
            {{ $client->name }} asked to sign you out of {{ $appName }}.
        @endif
        This signs you out of every app you signed in to with this account.
    </p>
    <form method="post" action="{{ $confirmUrl }}" class="actions">
        <input type="hidden" name="_token" value="{{ $csrfToken }}" autocomplete="off">
        @foreach ($parameters as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <button type="submit">Sign out</button>
        <a href="{{ $homeUrl }}">Stay signed in</a>
    </form>
@endsection
