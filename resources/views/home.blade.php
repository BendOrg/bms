@extends('layouts.app')

@section('content')
    <x-page-heading>Welcome to Bend BMS</x-page-heading>
    <x-flash-messages />

    <x-card tone="amber" class="mt-4 max-w-xl">
        <p class="text-bend-soft">The place where the residents of Bend run the neighbourhood together.</p>
        <div class="mt-4 flex flex-wrap items-center gap-3">
            <a href="{{ route('register.me', [], false) }}"><x-button type="button">My details</x-button></a>
            @can('view-register')
                <a href="{{ route('register.overview', [], false) }}"><x-button type="button" variant="secondary">Residents</x-button></a>
            @endcan
        </div>
    </x-card>
@endsection
