@extends('layouts.app')
@section('title', 'Set up two-step log-in')
@section('content')
    <x-page-heading>Set up two-step log-in</x-page-heading>

    <x-card tone="teal">
        <div class="flex flex-col gap-4">
            <p>Install an authenticator app on your phone: Google Authenticator, Microsoft Authenticator or 2FAS all work. In the app, add an account and scan this picture.</p>
            <div class="w-fit rounded-lg border border-bend-line bg-white p-2">{!! $qr !!}</div>
            <p class="text-sm">Cannot scan it? Type this key into the app instead:</p>
            <p class="font-mono text-lg tracking-wider">{{ $secretText }}</p>
            <form method="POST" action="{{ route('core.me.two-step.store', [], false) }}" class="flex flex-wrap items-end gap-2">
                @csrf
                <x-field label="The 6-digit code the app shows" name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="20" :old="false" />
                <x-field label="Your current password" type="password" name="current_password" required autocomplete="current-password" />
                <x-button>Turn on two-step log-in</x-button>
            </form>
            <p class="text-sm"><a href="{{ app(\Modules\Core\Pages\PersonPages::class)->own() }}">Back to my details</a></p>
        </div>
    </x-card>
@endsection
