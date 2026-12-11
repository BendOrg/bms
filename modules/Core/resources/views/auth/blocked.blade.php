@extends('core::layouts.guest')
@section('title', 'Log-in paused')
@section('content')
    <h2 class="mb-4 text-lg font-semibold text-bend-teal-dark">Log-in paused for your internet address</h2>
    <p class="mb-3 text-sm">There were too many failed log-ins from your internet address, so log-in from it is paused until {{ $until->timezone(config('app.timezone'))->format('j F Y, g:i a') }}.</p>
    <p class="text-sm text-bend-soft">If this is a mistake, ask the Secretary or Treasurer: they can lift the pause.</p>
@endsection
