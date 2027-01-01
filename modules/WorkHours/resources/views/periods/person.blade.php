@extends('layouts.app')
@section('title', $person->name.' '.$period->label())
@section('content')
    <div class="flex flex-wrap items-center justify-between gap-x-6">
        <x-page-heading :sub="$period->label()">{{ $person->name }}</x-page-heading>
        <div class="print:hidden"><x-workhours::period-picker :periods="$periods" :period="$period" to="person" :person="$person->id" /></div>
    </div>
    <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
        <x-back-link href="{{ route('wh.periods.households', $period->key(), false) }}">Hours by household</x-back-link>
        @foreach ($homes as $home)
            <x-back-link href="{{ route('wh.periods.household', [$period->key(), $home->id], false) }}">Lot {{ $home->lotNo }}, {{ $home->label }}</x-back-link>
        @endforeach
        <x-print-button class="ml-auto" />
    </div>

    <x-heading size="2xl" class="mb-2">Tasks: @hours($hours) h</x-heading>
    @if ($tasks === [])
        <x-empty>No hours count for this person in this period.</x-empty>
    @else
        <x-table label="Hours by task">
            <thead>
                <tr><th>Task</th><th>Date</th><th>Note</th><th class="text-right">Hours</th></tr>
            </thead>
            @foreach ($tasks as $task)
                <tbody>
                    <tr>
                        <td colspan="3" class="font-semibold"><a href="{{ route('wh.periods.task', [$period->key(), $task->task->id], false) }}">{{ $task->task->path() }}</a></td>
                        <td class="text-right font-semibold tabular-nums">@hours($task->hours)</td>
                    </tr>
                    @foreach ($task->entries as $entry)
                        <tr>
                            <td></td>
                            <td class="whitespace-nowrap">@date($entry->work_date)</td>
                            <td class="min-w-48">
                                {{ $entry->noteBesideTask() }}
                                @if ($entry->worker_contact_id !== $entry->credit_contact_id)
                                    <span class="block text-xs text-muted">Worked by {{ $entry->worker->name }}</span>
                                @endif
                            </td>
                            <td class="text-right tabular-nums">@hours($entry->hours)</td>
                        </tr>
                    @endforeach
                </tbody>
            @endforeach
        </x-table>
    @endif

    @if ($forOthers !== [])
        <x-heading size="2xl" class="mb-2 mt-6">Worked for somebody else</x-heading>
        <x-help class="mb-2 max-w-3xl">These hours count for the person named, not for {{ $person->name }}.</x-help>
        <x-table label="Worked for somebody else">
            <thead>
                <tr><th>Task</th><th>Date</th><th>Counts for</th><th>Note</th><th class="text-right">Hours</th></tr>
            </thead>
            <tbody>
                @foreach ($forOthers as $entry)
                    <tr>
                        <td>{{ $entry->task->path() }}</td>
                        <td class="whitespace-nowrap">@date($entry->work_date)</td>
                        <td><a href="{{ route('wh.periods.person', [$period->key(), $entry->credit_contact_id], false) }}">{{ $entry->creditTo->name }}</a></td>
                        <td class="min-w-48">{{ $entry->noteBesideTask() }}</td>
                        <td class="text-right tabular-nums">@hours($entry->hours)</td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
