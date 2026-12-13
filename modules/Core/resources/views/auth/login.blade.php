@extends('core::layouts.guest')
@section('title', 'Log in')
@section('content')
    <h2 class="mb-4 text-lg font-semibold text-bend-teal-dark">Log in</h2>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    <form method="POST" action="/login" class="space-y-4">
        @csrf
        <x-input label="Email" name="email" type="email" :value="old('email')" required autofocus autocomplete="username" :error="$errors->first('email')" full />
        <x-input label="Password" name="password" type="password" required autocomplete="current-password" full />
        @include('core::auth.turnstile')
        <x-button class="w-full">Log in</x-button>
    </form>
    <p class="mt-4 text-center text-sm"><a href="/password/forgot" class="text-bend-teal underline">Forgot your password?</a></p>
@endsection
