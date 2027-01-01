@extends('layouts.app')

@section('content')
    <div class="flex flex-wrap items-baseline justify-between gap-x-4">
        <x-page-heading>{{ $greeting }}</x-page-heading>
        <p class="mb-3 text-muted sm:mb-0">@weekdayDayMonth($today)</p>
    </div>

    @if ($checklist !== [])
        <x-card tone="amber" class="mb-6">
            <x-card-title>Please set these up</x-card-title>
            <ul class="mt-2 space-y-2">
                @foreach ($checklist as $item)
                    <x-checklist-line :href="$item->href" :done="$item->done">{{ $item->text }}</x-checklist-line>
                @endforeach
            </ul>
        </x-card>
    @endif

    @if ($actions !== null)
        <div class="mb-6 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">{{ $actions }}</div>
    @endif

    <div class="grid gap-4 md:grid-cols-2 md:items-start">
        {{-- With neither a summary nor a to-do, this card is not shown. The summary names itself (#452): "Your work hours". --}}
        @if ($summary !== null || $todo !== null)
            <x-card tone="teal">
                @if ($summary !== null)
                    <div class="mb-4 space-y-2">{{ $summary }}</div>
                @endif
                {{-- "Nothing to do" would contradict an open checklist above (#475). --}}
                @if ($todo !== null || $checklist === [])
                    <x-card-title>To do</x-card-title>
                @endif
                @if ($todo !== null)
                    <ul class="mt-1 space-y-1">{{ $todo }}</ul>
                @elseif ($checklist === [])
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
