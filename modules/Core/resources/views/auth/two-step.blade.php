@extends('core::layouts.guest')
@section('title', 'Two-step log-in')
@section('content')
    <x-card-title class="mb-4">Two-step log-in</x-card-title>
    <form method="POST" action="{{ route('core.login.two-step.verify', [], false) }}" class="space-y-4">
        @csrf
        @if ($recovery)
            <p class="text-sm">Type one of the recovery codes you saved when you set up two-step log-in. Each code works once.</p>
            <x-field label="Recovery code" name="recovery" required autofocus autocomplete="off" maxlength="40" full :old="false" />
        @else
            <p class="text-sm">Open the authenticator app on your phone and type the 6-digit code it shows for Bend BMS.</p>
            <x-field label="Code" name="code" required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="20" full :old="false" />
        @endif
        <x-button class="w-full">Log in</x-button>
    </form>
    <p class="mt-4 flex flex-wrap justify-center gap-2">
        @if ($recovery)
            <x-button variant="secondary" size="sm" :href="route('core.login.two-step', [], false)">Use the code from your app instead</x-button>
        @else
            <x-button variant="secondary" size="sm" :href="route('core.login.two-step', [], false).'?recovery=1'">Use a recovery code instead</x-button>
        @endif
        <x-back-link :href="route('core.login', [], false)">Back to log in</x-back-link>
    </p>
@endsection
