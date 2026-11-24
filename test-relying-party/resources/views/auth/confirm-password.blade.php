@extends('layout')

@section('title', 'Confirm your password')

@section('content')
    <div class="card">
        <h2>Confirm your password</h2>
        <p>Please confirm your password before you go on.</p>
        @if ($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif
        <form method="post" action="{{ route('password.confirm.store') }}">
            @csrf
            <p><label>Password<br><input type="password" name="password" autocomplete="current-password" required autofocus></label></p>
            <button type="submit">Confirm</button>
        </form>
    </div>
@endsection
