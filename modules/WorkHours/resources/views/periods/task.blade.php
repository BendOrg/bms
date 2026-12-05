@extends('layouts.app')
@section('title', 'Entries on '.$task->name.' '.$period->label())
@section('content')
    @php($number = fn (float $value) => \Modules\WorkHours\Entries\RecordEntry::number($value))
    <x-page-heading>Entries on {{ $task->name }}: {{ $period->label() }}</x-page-heading>

    <p class="mb-4 flex flex-wrap items-center gap-3 text-sm print:hidden">
        <a href="/work-hours/periods/{{ $period->key() }}/unapproved">&larr; Hours on unapproved tasks</a>
    </p>
    <p class="mb-4 max-w-3xl text-sm text-bend-soft">{{ $task->project->group->label() }}: {{ $task->project->name }}. The entries that count in this period, and the withdrawn ones struck through. This page is for staff only; the GM reports name nobody.</p>

    @if ($entries->isEmpty())
        <p class="text-sm text-bend-soft">No hours on this task count in this period.</p>
    @else
        <x-table>
            <thead>
                <tr><th>Date</th><th>Who did the work</th><th>Counts for</th><th class="text-right">Hours</th><th>Source</th><th>Withdrawn</th></tr>
            </thead>
            <tbody>
                @foreach ($entries as $entry)
                    @php($struck = $entry->withdrawn_at !== null)
                    <tr @class(['text-bend-soft' => $struck])>
                        <td @class(['whitespace-nowrap', 'line-through' => $struck])>{{ $entry->work_date->format('j M Y') }}</td>
                        <td @class(['line-through' => $struck])>{{ $entry->worker->name() }}</td>
                        <td @class(['line-through' => $struck])>{{ $entry->creditTo->name() }}</td>
                        <td @class(['text-right tabular-nums', 'line-through' => $struck])>{{ $number($entry->hours) }}</td>
                        <td @class(['line-through' => $struck])>{{ \Modules\WorkHours\Entries\DoubleCheck::source($entry) }}</td>
                        <td>
                            @if ($struck)
                                <x-badge>Withdrawn</x-badge> {{ $entry->withdrawal_reason }}
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
