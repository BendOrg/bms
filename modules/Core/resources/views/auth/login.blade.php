@extends('core::layouts.guest')
@section('title', 'Log in')
@section('content')
    <h2 class="mb-4 text-lg font-semibold text-bend-teal-dark">Log in</h2>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    <form method="POST" action="{{ route('core.login.attempt', [], false) }}" class="space-y-4">
        @csrf
        <x-field label="Email" name="email" type="email" required autofocus autocomplete="username" full />
        <x-field label="Password" name="password" type="password" required autocomplete="current-password" full :error="null" />
        @include('core::auth.turnstile')
        <x-button class="w-full">Log in</x-button>
    </form>
    <p class="mt-4 text-center text-sm"><a href="{{ route('core.password.forgot', [], false) }}">Forgot your password?</a></p>
@endsection
