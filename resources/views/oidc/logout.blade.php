@extends('oidc.layout')

@section('title', 'Sign out')

@section('content')
    <h1>Sign out?</h1>
    <p>
        @if ($client)
            {{ $client->name }} asked to sign you out of {{ config('app.name') }}.
        @endif
        This signs you out of every app you signed in to with this account.
    </p>
    <form method="post" action="{{ route('lanyard.logout.confirm') }}" class="actions">
        @csrf
        @foreach ($parameters as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <button type="submit">Sign out</button>
        <a href="{{ url('/') }}">Stay signed in</a>
    </form>
@endsection
