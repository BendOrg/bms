@extends('layouts.app')
@section('title', $line->label.' '.$period->label())
@section('content')
    <div class="flex flex-wrap items-center justify-between gap-x-6">
        <x-page-heading :sub="$period->label()">Lot {{ $line->lotNo }}, {{ $line->label }}</x-page-heading>
        <div class="print:hidden"><x-workhours::period-picker :periods="$periods" :period="$period" to="household" :household="$line->id" /></div>
    </div>
    <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
        <x-back-link href="{{ route('wh.periods.households', $period->key(), false) }}">Hours by household</x-back-link>
        <x-print-button class="ml-auto" />
    </div>

    <x-heading size="2xl" class="mb-2">People</x-heading>
    @if ($line->people === [])
        <x-empty>Nobody lived here in this period.</x-empty>
    @else
        <x-table label="People in this household">
            <thead>
                <tr><th>Person</th><th class="text-right">Hours</th><th class="text-right">Entries</th></tr>
            </thead>
            <tbody>
                @foreach ($line->people as $person)
                    <tr>
                        <td><a href="{{ route('wh.periods.person', [$period->key(), $person->person->id], false) }}">{{ $person->name }}</a>@if ($person->listedUnder !== null)<span class="block text-xs text-muted">Hours are listed under {{ $person->listedUnder }}</span>@endif</td>
                        <td class="text-right tabular-nums">@hours($person->hours)</td>
                        <td class="text-right tabular-nums">{{ $person->entries }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif

    <x-heading size="2xl" class="mb-2 mt-6">Tasks: @hours($line->hours) h</x-heading>
    @if ($line->tasks === [])
        <x-empty>This household has no hours in this period.</x-empty>
    @else
        <x-table label="Tasks of this household">
            <thead>
                <tr><th>Task</th><th>Who did it</th><th class="text-right">Hours</th></tr>
            </thead>
            <tbody>
                @foreach ($line->tasks as $task)
                    <tr class="break-inside-avoid">
                        <td><x-workhours::task-lines :task="$task->task" :href="route('wh.periods.task', [$period->key(), $task->task->id], false)" /></td>
                        <td>
                            @foreach ($task->people as $person)
                                <p><a href="{{ route('wh.periods.person', [$period->key(), $person->person->id], false) }}">{{ $person->name }}</a> <span class="text-muted tabular-nums">@hours($person->hours) h</span></p>
                            @endforeach
                        </td>
                        <td class="text-right font-semibold tabular-nums">@hours($task->hours)</td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
