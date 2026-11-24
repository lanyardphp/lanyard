@extends('layout')

@section('title', 'Forgot your password?')

@section('content')
    <div class="card">
        <h2>Forgot your password?</h2>
        @if ($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif
        <form method="post" action="{{ route('password.email') }}">
            @csrf
            <p><label>Email<br><input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus></label></p>
            <button type="submit">Email me a reset link</button>
        </form>
    </div>
@endsection
