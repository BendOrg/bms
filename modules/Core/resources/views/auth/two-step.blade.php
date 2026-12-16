@extends('core::layouts.guest')
@section('title', 'Two-step log-in')
@section('content')
    <h2 class="mb-4 text-lg font-semibold text-bend-teal-dark">Two-step log-in</h2>
    <form method="POST" action="/login/two-step" class="space-y-4">
        @csrf
        @if ($recovery)
            <p class="text-sm">Type one of the recovery codes you saved when you set up two-step log-in. Each code works once.</p>
            <x-input label="Recovery code" name="recovery" required autofocus autocomplete="off" maxlength="40" :error="$errors->first('recovery')" full />
        @else
            <p class="text-sm">Open the authenticator app on your phone and type the 6-digit code it shows for Bend BMS.</p>
            <x-input label="Code" name="code" required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="20" :error="$errors->first('code')" full />
        @endif
        <x-button class="w-full">Log in</x-button>
    </form>
    <p class="mt-4 text-center text-sm">
        @if ($recovery)
            <a href="/login/two-step" class="text-bend-teal underline">Use the code from your app instead</a>
        @else
            <a href="/login/two-step?recovery=1" class="text-bend-teal underline">Use a recovery code instead</a>
        @endif
    </p>
    <p class="mt-2 text-center text-sm"><a href="/login" class="text-bend-teal underline">Back to log in</a></p>
@endsection
