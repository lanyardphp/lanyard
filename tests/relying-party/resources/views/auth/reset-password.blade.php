@extends('layout')

@section('title', 'Choose a new password')

@section('content')
    <div class="card">
        <h2>Choose a new password</h2>
        @if ($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif
        <form method="post" action="{{ route('password.update') }}">
            @csrf
            <input type="hidden" name="token" value="{{ $request->route('token') }}">
            <p><label>Email<br><input type="email" name="email" value="{{ old('email', $request->query('email')) }}" autocomplete="username" required></label></p>
            <p><label>New password<br><input type="password" name="password" autocomplete="new-password" required autofocus></label></p>
            <p><label>New password again<br><input type="password" name="password_confirmation" autocomplete="new-password" required></label></p>
            <button type="submit">Reset password</button>
        </form>
    </div>
@endsection
