@extends('core::layouts.guest')
@section('title', 'Set your password')
@section('content')
    <h2 class="mb-4 text-lg font-semibold text-bend-teal-dark">Set your password</h2>
    <p class="mb-4 text-sm text-bend-soft">At least {{ config('bms.password_min_length') }} characters. This link works once.</p>
    <form method="POST" action="/password/set" class="space-y-4">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <div>
            <label for="email" class="block text-sm font-medium">Email</label>
            <input id="email" name="email" type="email" value="{{ old('email', $email) }}" required
                   class="mt-1 w-full rounded-lg border border-bend-line px-3 py-2">
            @error('email')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="password" class="block text-sm font-medium">New password</label>
            <input id="password" name="password" type="password" required autocomplete="new-password"
                   class="mt-1 w-full rounded-lg border border-bend-line px-3 py-2">
            @error('password')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="password_confirmation" class="block text-sm font-medium">Repeat the password</label>
            <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password"
                   class="mt-1 w-full rounded-lg border border-bend-line px-3 py-2">
        </div>
        <x-button class="w-full">Set password</x-button>
    </form>
@endsection
