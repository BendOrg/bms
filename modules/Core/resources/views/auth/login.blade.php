@extends('core::layouts.guest')
@section('title', 'Log in')
@section('content')
    <h2 class="mb-4 text-lg font-semibold text-bend-teal-dark">Log in</h2>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    <form method="POST" action="/login" class="space-y-4">
        @csrf
        <div>
            <label for="email" class="block text-sm font-medium">Email</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username"
                   class="mt-1 w-full rounded-lg border border-bend-line px-3 py-2">
            @error('email')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="password" class="block text-sm font-medium">Password</label>
            <input id="password" name="password" type="password" required autocomplete="current-password"
                   class="mt-1 w-full rounded-lg border border-bend-line px-3 py-2">
        </div>
        <x-button class="w-full">Log in</x-button>
    </form>
@endsection
