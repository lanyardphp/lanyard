@extends('layout')

@section('title', 'Sign in')

@section('content')
    <div class="card">
        <h2>Sign in</h2>
        @if ($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif
        @if (filled(old('email')))
            {{-- An address at no SSO domain, sent back by lanyard/connect's oidc.email: its password. --}}
            <form method="post" action="{{ route('login') }}">
                @csrf
                <p><label>Email<br><input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required></label></p>
                <p><label>Password<br><input type="password" name="password" autocomplete="current-password" required autofocus></label></p>
                <button type="submit">Sign in</button>
            </form>
        @else
            {{-- The email first: an address at an SSO domain (lanyard-connect.domains) goes straight to its IdP. --}}
            <form method="post" action="{{ route('oidc.email') }}">
                @csrf
                <p><label>Email<br><input type="email" name="email" autocomplete="username" required autofocus></label></p>
                <button type="submit">Continue</button>
            </form>
        @endif
        <p><a href="{{ route('password.request') }}">Forgot your password?</a></p>
    </div>
    <div class="card">
        <h2>Company account</h2>
        <a class="button" href="{{ route('oidc.login') }}">Sign in with SSO</a>
    </div>
    <p>No account yet? <a href="{{ route('register') }}">Register</a></p>
@endsection
