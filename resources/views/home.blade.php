@extends('layouts.app')

@section('content')
    <x-page-heading>Welcome to Bend BMS</x-page-heading>

    <x-card tone="amber" class="mt-4 max-w-xl">
        <p class="text-bend-soft">The place where the residents of Bend run the neighbourhood together.</p>
        <div class="mt-4 flex flex-wrap items-center gap-3">
            @if (auth()->user()->person)
                <a href="/me"><x-button type="button">My details</x-button></a>
            @endif
            @can('view-register')
                <a href="/register"><x-button type="button" variant="secondary">Who lives where</x-button></a>
            @endcan
        </div>
    </x-card>
@endsection
