@extends('core::layouts.guest')
@section('title', 'Forgot your password?')
@section('content')
    <x-card-title class="mb-4">Forgot your password?</x-card-title>
    <x-help class="mb-4">Type the email you log in with. We will send it a link to choose a new password.</x-help>
    <form method="POST" action="{{ route('core.password.forgot.send', [], false) }}" class="space-y-4">
        @csrf
        <x-field label="Email" name="email" type="email" required autofocus autocomplete="username" full />
        @include('core::auth.turnstile')
        <x-button class="w-full">Send me a link</x-button>
    </form>
    <p class="mt-4 text-center"><x-back-link :href="route('core.login', [], false)">Back to log in</x-back-link></p>
@endsection
