@extends('layouts.app')

@section('content')
    <x-page-heading>Welcome to Bend BMS</x-page-heading>

    <x-card tone="amber" class="mt-4 max-w-xl">
        <p class="text-sm text-bend-soft">Use the menu above to move around.</p>
        <div class="mt-4 flex items-center gap-4">
            <x-button type="button" hx-get="/partials/server-time" hx-target="#time">Show server time</x-button>
            <span id="time" class="text-sm text-bend-soft"></span>
        </div>
    </x-card>
@endsection
