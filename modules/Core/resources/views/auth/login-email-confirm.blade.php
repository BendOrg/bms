@extends('core::layouts.guest')
@section('title', 'Confirm your new log-in email')
@section('content')
    <x-card-title class="mb-4">Confirm your new log-in email</x-card-title>
    @if ($refusal !== null)
        <p class="text-sm">{{ $refusal }}</p>
        <p class="mt-4 text-center"><x-button variant="secondary" size="sm" :href="route('core.login', [], false)">Go to log in</x-button></p>
    @else
        <p class="mb-4 text-sm">A system admin asked to change your log-in email to <strong>{{ $newEmail }}</strong>. To agree, type your BMS password, and the code from your app if you use two-step log-in. Your old address gets a notice, and you are logged out everywhere.</p>
        <form method="POST" action="{{ route('core.login-email.confirm', $token, false) }}" class="space-y-4">
            @csrf
            <x-field label="Your password" type="password" name="current_password" required autofocus autocomplete="current-password" full />
            <x-field label="The 6-digit code from your app" needed="if you use two-step log-in" name="current_code" inputmode="numeric" autocomplete="one-time-code" maxlength="20" full :old="false" />
            @include('core::auth.turnstile')
            <x-button class="w-full">Yes, use this email</x-button>
        </form>
        <p class="mt-4 text-center text-sm">If you did not ask for this, leave this page: nothing changes.</p>
    @endif
@endsection
