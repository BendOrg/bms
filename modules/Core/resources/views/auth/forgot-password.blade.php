@extends('core::layouts.guest')
@section('title', 'Forgot your password?')
@section('content')
    <h2 class="mb-4 text-lg font-semibold text-bend-teal-dark">Forgot your password?</h2>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    <p class="mb-4 text-sm text-bend-soft">Type the email you log in with. We will send it a link to choose a new password.</p>
    <form method="POST" action="{{ route('core.password.forgot.send', [], false) }}" class="space-y-4">
        @csrf
        <x-field label="Email" name="email" type="email" required autofocus autocomplete="username" full />
        @include('core::auth.turnstile')
        <x-button class="w-full">Send me a link</x-button>
    </form>
    <p class="mt-4 text-center text-sm"><a href="{{ route('core.login', [], false) }}">Back to log in</a></p>
@endsection
