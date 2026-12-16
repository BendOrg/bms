@extends('layouts.app')

@section('content')
    <x-page-heading>Welcome to Bend BMS</x-page-heading>
    <x-flash-messages />

    <x-card tone="amber" class="mt-4 max-w-xl">
        <p class="text-bend-soft">The place where the residents of Bend run the neighbourhood together.</p>
        <div class="mt-4 flex flex-wrap items-center gap-3">
            <x-button :href="route('register.me', [], false)">My details</x-button>
            @can('view-register')
                <x-button :href="route('register.overview', [], false)" variant="secondary">Residents</x-button>
            @endcan
        </div>
    </x-card>
@endsection
