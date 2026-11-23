@extends('lanyard::layout')

@section('title', 'No access')

@section('content')
    <h1>You can’t use {{ $client->name }}</h1>
    @if ($pending)
        <p class="status">Request pending</p>
        <p>You’ve asked for access to {{ $client->name }}. Once whoever looks after it approves, sign in to {{ $client->name }} again.</p>
        <div class="actions">
            <a href="{{ $backUrl }}">Back to {{ $client->name }}</a>
        </div>
    @elseif ($client->requestable)
        <p>Your account hasn’t been given access to {{ $client->name }}. You can ask whoever looks after it.</p>
        <form method="post" action="{{ $requestUrl }}">
            <input type="hidden" name="_token" value="{{ $csrfToken }}" autocomplete="off">
            @foreach ($parameters as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <label for="reason">Why you need it <span class="optional">(optional)</span></label>
            <input type="text" id="reason" name="reason" value="{{ $reason }}" maxlength="500" @if ($reasonError !== '') aria-invalid="true" aria-describedby="reason-error" @endif>
            @if ($reasonError !== '')
                <p id="reason-error" class="error">{{ $reasonError }}</p>
            @endif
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
