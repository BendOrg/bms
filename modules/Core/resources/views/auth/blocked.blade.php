@extends('core::layouts.guest')
@section('title', 'Log-in paused')
@section('content')
    <x-card-title class="mb-4">Log-in paused for your internet address</x-card-title>
    <p class="mb-3 text-sm">There were too many failed log-ins from your internet address, so log-in from it is paused until @datetime($until).</p>
    <x-help>If this is a mistake, ask a system admin: they can lift the pause.</x-help>
@endsection
