@extends('oidc.layout')

@section('title', 'Something went wrong')

@section('content')
    <h1>That didn’t work</h1>
    <p>{{ $reason }}</p>
    <div class="actions">
        <a href="{{ url('/') }}">Go to {{ config('app.name') }}</a>
    </div>
@endsection
