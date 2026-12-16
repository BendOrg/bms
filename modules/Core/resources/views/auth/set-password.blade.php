@extends('core::layouts.guest')
@section('title', 'Set your password')
@section('content')
    <h2 class="mb-4 text-lg font-semibold text-bend-teal-dark">Set your password</h2>
    <p class="mb-4 text-sm text-bend-soft">At least {{ \Modules\Core\Security\SecurityConfig::int('password_min_length') }} characters, and not a password known from data breaches. A few ordinary words strung together work well. This link works once.</p>
    <form method="POST" action="{{ route('core.password.store', [], false) }}" class="space-y-4">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <x-field label="Email" name="email" type="email" :value="$email" required full />
        <x-field label="New password" name="password" type="password" required autocomplete="new-password" full />
        <x-field label="Repeat the password" name="password_confirmation" type="password" required autocomplete="new-password" full :error="null" />
        @include('core::auth.turnstile')
        <x-button class="w-full">Set password</x-button>
    </form>
    <p class="mt-4 text-center text-sm"><a href="{{ route('core.password.forgot', [], false) }}">Forgot your password?</a></p>
@endsection
