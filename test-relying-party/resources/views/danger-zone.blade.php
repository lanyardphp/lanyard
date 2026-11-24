@extends('layout')

@section('content')
    <div class="card">
        <h2>Danger zone</h2>
        <p>Only reachable when the identity provider verified you in the last {{ config('lanyard-connect.max_age') }} seconds.</p>
        <dl>
            <dt>Verified at (auth_time)</dt>
            <dd data-testid="auth-time" data-value="{{ auth()->user()->claim('auth_time') }}">{{ \Illuminate\Support\Carbon::createFromTimestamp(auth()->user()->claim('auth_time'))->toDateTimeString() }}</dd>
            <dt>Assurance (acr)</dt><dd>{{ auth()->user()->claim('acr') }}</dd>
            <dt>Methods (amr)</dt><dd>{{ implode(', ', (array) auth()->user()->claim('amr')) }}</dd>
        </dl>
    </div>
@endsection
