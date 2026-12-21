@extends('layout')

@section('title', 'Register')

@section('content')
    <div class="card">
        <h2>Register</h2>
        @if ($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif
        <form method="post" action="{{ route('register') }}">
            @csrf
            <p><label>Name<br><input type="text" name="name" value="{{ old('name') }}" autocomplete="name" required autofocus></label></p>
            <p><label>Email<br><input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required></label></p>
            <p><label>Password<br><input type="password" name="password" autocomplete="new-password" required></label></p>
            <p><label>Password again<br><input type="password" name="password_confirmation" autocomplete="new-password" required></label></p>
            <button type="submit">Register</button>
        </form>
    </div>
@endsection
