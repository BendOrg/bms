@extends('core::layouts.guest')
@section('title', 'Forgot your password?')
@section('content')
    <h2 class="mb-4 text-lg font-semibold text-bend-teal-dark">Forgot your password?</h2>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    <p class="mb-4 text-sm text-bend-soft">Type the email you log in with. We will send it a link to choose a new password.</p>
    <form method="POST" action="/password/forgot" class="space-y-4">
        @csrf
        <x-input label="Email" name="email" type="email" :value="old('email')" required autofocus autocomplete="username" :error="$errors->first('email')" full />
        @include('core::auth.turnstile')
        <x-button class="w-full">Send me a link</x-button>
    </form>
    <p class="mt-4 text-center text-sm"><a href="/login" class="text-bend-teal underline">Back to log in</a></p>
@endsection
