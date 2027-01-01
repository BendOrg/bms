@extends('layouts.app')
@section('title', 'Work hours sheet')
@section('content')
    <div class="print:hidden">
        <x-page-heading>Print a work hours sheet</x-page-heading>
        <p class="mb-4 max-w-3xl text-sm text-bend-soft">A sheet for writing hours down by hand: 14 lines, and the codes of the tasks open now. Hand the filled-in sheet to someone who enters paper sheets.</p>
        <div class="mb-6 flex flex-wrap items-end gap-3 text-sm">
            {{-- The sheet follows a change at once, so Print never prints the one chosen before; without scripting Show sends it. --}}
            <form method="GET" action="{{ route('wh.paper.print', [], false) }}" class="flex flex-wrap items-end gap-2"
                hx-get="{{ route('wh.paper.print', [], false) }}" hx-trigger="change" hx-target="#main" hx-select="#main" hx-swap="outerHTML" hx-push-url="true">
                {{-- :error="null": A filter: nothing in it is refused, and another form's errors are not its own (#215). --}}
                <x-field type="select" name="person" label="Whose sheet" :error="null">
                    <option value="">Blank, name filled in by hand</option>
                    @foreach ($people as $someone)
                        <option value="{{ $someone->id }}" @selected($person?->id === $someone->id)>{{ $someone->name }}</option>
                    @endforeach
                </x-field>
                <x-field type="select" name="period" label="Period" :error="null">
                    @foreach ($periods as $choice)
                        <option value="{{ $choice->key() }}" @selected($choice->key() === $period->key())>{{ $choice->label() }}</option>
                    @endforeach
                </x-field>
                <noscript><x-button variant="secondary">Show</x-button></noscript>
            </form>
            <x-print-button />
        </div>
        @if ($notInPeriod !== null)
            <x-flash kind="error">{{ $notInPeriod->name }} neither lived at Bend nor owned a lot there in {{ $period->label() }}, so this sheet has no name on it.</x-flash>
        @endif
    </div>

    <div class="rounded-xl border border-gray-200 bg-white p-6 print:border-0 print:p-0">
        <x-print-header class="mb-2" />
        <p class="text-xl font-bold">Bend work hours sheet</p>
        <div class="mt-3 grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2 print:grid-cols-2">
            <p>Name: @if ($person !== null)<b>{{ $person->name }}</b>@else<span class="inline-block w-56 border-b border-gray-500">&nbsp;</span>@endif</p>
            <p>Period: <b>{{ $period->label() }}</b></p>
            <p>Sheet number (filled in when handed in): <span class="inline-block w-28 border-b border-gray-500">&nbsp;</span></p>
            <p>Handed in on: <span class="inline-block w-28 border-b border-gray-500">&nbsp;</span></p>
        </div>

        <table class="mt-4 w-full border-collapse text-sm">
            <thead>
                <tr class="text-left">
                    <th scope="col" class="w-28 border border-gray-500 px-2 py-1">Date</th>
                    <th scope="col" class="w-24 border border-gray-500 px-2 py-1">Task code</th>
                    <th scope="col" class="w-20 border border-gray-500 px-2 py-1">Hours</th>
                    <th scope="col" class="border border-gray-500 px-2 py-1">What you did</th>
                </tr>
            </thead>
            <tbody>
                @for ($line = 1; $line <= 14; $line++)
                    <tr data-line class="h-9">
                        <td class="border border-gray-500"></td><td class="border border-gray-500"></td><td class="border border-gray-500"></td><td class="border border-gray-500"></td>
                    </tr>
                @endfor
                <tr class="h-9">
                    <td colspan="2" class="border border-gray-500 px-2 text-right font-semibold">Total hours</td>
                    <td class="border border-gray-500"></td>
                    <td class="border border-gray-500"></td>
                </tr>
            </tbody>
        </table>
        <p class="mt-2 text-xs">One line per day and task. If the task is not listed below, leave the code empty and write the group and what you did.</p>

        <h2 class="mt-6 mb-2 text-base font-bold break-after-avoid">Task codes</h2>
        @if ($tasks->isEmpty())
            <p class="text-sm">No tasks are open at the moment.</p>
        @else
            <div class="columns-1 gap-8 text-xs sm:columns-2 print:columns-2">
                @foreach ($tasks->groupBy(fn ($task) => $task->project->group->label().': '.$task->project->name) as $heading => $group)
                    <div class="mb-2 break-inside-avoid">
                        <p class="font-semibold">{{ $heading }}</p>
                        <ul>
                            @foreach ($group as $task)
                                <li><span class="inline-block w-12 font-mono font-semibold">T{{ $task->id }}</span>{{ $task->name }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
@endsection
