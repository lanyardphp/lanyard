@extends('layout')

@section('title', 'Two-factor authentication')

@section('content')
    <div class="card">
        <h2>Two-factor authentication</h2>
        @if ($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif
        <form method="post" action="{{ route('two-factor.login') }}">
            @csrf
            <p><label>The code from your authenticator app<br><input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" autofocus></label></p>
            <p><label>Or a recovery code<br><input type="text" name="recovery_code" autocomplete="off"></label></p>
            <button type="submit">Sign in</button>
        </form>
    </div>
@endsection
