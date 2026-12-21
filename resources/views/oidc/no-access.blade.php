@extends('oidc.layout')

@section('title', 'No access')

@section('content')
    <svg role="img" aria-label="Not yours yet" width="40" height="40" viewBox="0 0 40 40"><circle cx="20" cy="20" r="17" class="off"/><path d="M13 20h14" stroke-width="3" stroke-linecap="round" class="dash"/></svg>
    <h1>You can’t use {{ $client->name }}</h1>
    @if ($pending)
        <p class="status">Request pending</p>
        <p>You’ve asked for access to {{ $client->name }}. The decision shows on <a href="{{ route('dashboard') }}">your apps page</a>; once it’s approved, sign in to {{ $client->name }} again.</p>
        <div class="actions">
            <a href="{{ $backUrl }}">Back to {{ $client->name }}</a>
        </div>
    @elseif ($client->requestable)
        <p>Your account hasn’t been given access to {{ $client->name }}. You can ask whoever looks after it; the decision shows on <a href="{{ route('dashboard') }}">your apps page</a>.</p>
        <form method="post" action="{{ route('lanyard.access-requests') }}">
            @csrf
            @foreach ($parameters as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <label for="reason">Why you need it <span class="optional">(optional)</span></label>
            <input type="text" id="reason" name="reason" value="{{ old('reason') }}" maxlength="500" @error('reason') aria-invalid="true" aria-describedby="reason-error" @enderror>
            @error('reason')
                <p id="reason-error" class="error"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg><span>{{ $message }}</span></p>
            @enderror
            <div class="actions">
                <button type="submit">Ask for access</button>
                <a href="{{ $backUrl }}">Back to {{ $client->name }}</a>
            </div>
        </form>
    @else
        <p>Your account hasn’t been given access to {{ $client->name }}. Whoever looks after it can give you access.</p>
        <div class="actions">
            <a href="{{ $backUrl }}">Back to {{ $client->name }}</a>
        </div>
    @endif
@endsection
