@extends('lanyard::layout')

@section('title', $continue ? 'Continue to '.$client->name : 'Allow '.$client->name)

@section('content')
    @if ($continue)
        <h1>Continue to {{ $client->name }}?</h1>
        <p>{{ $client->name }} is an app on this device. It asked to sign you in{{ $app ? ' and use '.$app->name.' for you' : '' }}.</p>
    @else
        <h1>Allow {{ $client->name }}?</h1>
        <p>{{ $client->name }} wants to {{ $app ? 'use '.$app->name.' for you' : 'sign you in with your '.$appName.' account' }}. It will be able to:</p>
        <ul class="scopes">
            @foreach ($scopes as $scope)
                <li>{{ $scope['description'] }}@if ($scope['remembered']) <span class="muted">(allowed before)</span>@endif</li>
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
        <p class="warning">This app runs on your device, and {{ $appName }} can’t check that it is the app it says it is. Only continue if you just started signing in to it yourself.</p>
    @endif
    <form method="post" action="{{ $consentUrl }}" class="actions">
        <input type="hidden" name="_token" value="{{ $csrfToken }}" autocomplete="off">
        @foreach ($parameters as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <button type="submit" name="decision" value="approve">{{ $continue ? 'Continue to '.$client->name : 'Allow' }}</button>
        <button type="submit" name="decision" value="deny" class="secondary">{{ $continue ? 'Cancel' : 'Deny' }}</button>
    </form>
@endsection
