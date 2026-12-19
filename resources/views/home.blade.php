@extends('layouts.app')

@section('content')
    <div class="flex flex-wrap items-baseline justify-between gap-x-4">
        <x-page-heading>{{ $greeting }}</x-page-heading>
        <p class="text-muted">@weekdayDayMonth($today)</p>
    </div>

    @if ($actions !== null)
        <div class="mb-6 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">{{ $actions }}</div>
    @endif

    <div class="grid gap-4 md:grid-cols-2 md:items-start">
        {{-- With neither a summary nor a to-do, the You card is not shown. --}}
        @if ($summary !== null || $todo !== null)
            <x-card tone="teal">
                <x-card-title>You</x-card-title>
                @if ($summary !== null)
                    <div class="mt-2 space-y-2">{{ $summary }}</div>
                @endif
                <x-card-title :level="3" class="mt-4 text-base">To do</x-card-title>
                @if ($todo !== null)
                    <ul class="mt-1 space-y-1">{{ $todo }}</ul>
                @else
                    <p class="mt-1 text-muted">Nothing to do right now.</p>
                @endif
            </x-card>
        @endif

        @if ($roles !== null)
            <x-card tone="amber">
                <x-card-title>For your groups and roles</x-card-title>
                <ul class="mt-2 space-y-1">{{ $roles }}</ul>
            </x-card>
        @endif
    </div>
@endsection
