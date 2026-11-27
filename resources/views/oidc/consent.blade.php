@extends('oidc.layout')

@section('title', $continue ? 'Continue to '.$client->name : 'Allow '.$client->name)

@section('content')
    @if ($continue)
        <h1>Continue to {{ $client->name }}?</h1>
        <p>{{ $client->name }} is an app on this device. It asked to sign you in{{ $app ? ' and use '.$app->name.' for you' : '' }}.</p>
    @else
        <h1>Allow {{ $client->name }}?</h1>
        <p>{{ $client->name }} wants to {{ $app ? 'use '.$app->name.' for you' : 'sign you in with your '.config('app.name').' account' }}. It will be able to:</p>
        <ul class="scopes" aria-label="What it will be able to do">
            @foreach ($scopes as $scope)
                <li><svg class="tick" width="16" height="16" viewBox="0 0 16 16" aria-hidden="true"><path d="M3.5 8.4l3 3 6-6.6" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span>{{ $scope['description'] }}@if ($scope['remembered']) <span class="muted">(allowed before)</span>@endif</span></li>
            @endforeach
        </ul>
    @endif
    <dl class="facts">
        @if ($clientHost !== null)
            <dt>Published by</dt>
            <dd>{{ $clientHost }}</dd>
        @endif
        <dt>Sends you back to</dt>
        <dd>{{ $redirectHost }}</dd>
    </dl>
    @if ($loopback)
        <p class="warning"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg><span>This app runs on your device, and {{ config('app.name') }} can’t check that it is the app it says it is. Only continue if you just started signing in to it yourself.</span></p>
    @endif
    <form method="post" action="{{ route('lanyard.consent') }}" class="actions">
        @csrf
        @foreach ($parameters as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <button type="submit" name="decision" value="deny" class="secondary">{{ $continue ? 'Cancel' : 'Deny' }}</button>
        <button type="submit" name="decision" value="approve">{{ $continue ? 'Continue to '.$client->name : 'Allow' }}</button>
    </form>
@endsection
