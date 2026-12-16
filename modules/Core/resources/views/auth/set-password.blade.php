@extends('core::layouts.guest')
@section('title', 'Set your password')
@section('content')
    <h2 class="mb-4 text-lg font-semibold text-bend-teal-dark">Set your password</h2>
    <p class="mb-4 text-sm text-bend-soft">At least {{ \Modules\Core\Security\SecurityConfig::int('password_min_length') }} characters, and not a password known from data breaches. A few ordinary words strung together work well. This link works once.</p>
    <form method="POST" action="/password/set" class="space-y-4">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <x-input label="Email" name="email" type="email" :value="old('email', $email)" required :error="$errors->first('email')" full />
        <x-input label="New password" name="password" type="password" required autocomplete="new-password" :error="$errors->first('password')" full />
        <x-input label="Repeat the password" name="password_confirmation" type="password" required autocomplete="new-password" full />
        @include('core::auth.turnstile')
        <x-button class="w-full">Set password</x-button>
    </form>
    <p class="mt-4 text-center text-sm"><a href="/password/forgot" class="text-bend-teal underline">Forgot your password?</a></p>
@endsection
