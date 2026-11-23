@extends('lanyard::layout')

@section('title', 'Something went wrong')

@section('content')
    <h1>That didn’t work</h1>
    <p>{{ $reason }}</p>
    <p><a href="{{ $homeUrl }}">Go to {{ $appName }}</a></p>
@endsection
