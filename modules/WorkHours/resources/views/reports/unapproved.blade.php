@extends('layouts.app')
@section('title', 'Hours on unapproved tasks '.$period->label())
@section('content')
    @php
        $number = fn (float $value) => \Modules\WorkHours\Entries\RecordEntry::number($value);
    @endphp

    @include('workhours::reports.print-header', ['heading' => 'hours on unapproved tasks', 'period' => $period, 'settingsInForce' => $settingsInForce])

    <div class="print:hidden">
        <x-page-heading>Hours on unapproved tasks: {{ $period->label() }}</x-page-heading>
        <p class="mb-4 flex flex-wrap items-center gap-3 text-sm">
            <a href="/work-hours/periods/{{ $period->key() }}/summary">Work-hours summary</a>
            <button type="button" data-print class="cursor-pointer rounded-lg border border-bend-teal px-2.5 py-1 text-bend-teal-dark hover:bg-white">Print</button>
        </p>
    </div>

    <div class="mb-8 grid max-w-2xl gap-4 sm:grid-cols-2">
        <x-card tone="amber" class="min-w-0"><p class="text-lg text-bend-soft">Hours on unapproved tasks</p><p class="text-4xl font-bold tabular-nums sm:text-5xl lg:text-6xl">{{ $number($total) }}</p></x-card>
        <x-card tone="teal" class="min-w-0"><p class="text-lg text-bend-soft">Unapproved tasks</p><p class="text-4xl font-bold tabular-nums sm:text-5xl lg:text-6xl">{{ $taskCount }}</p></x-card>
    </div>

    @if ($groups === [])
        <p class="max-w-3xl text-bend-soft">No hours were recorded on unapproved tasks in this period.</p>
    @else
        <p class="mb-4 max-w-3xl text-sm text-bend-soft">These hours are recorded against tasks the group's convenors have not approved. Hours on these tasks count already. Approval only records that a convenor looked at the task.</p>
        @foreach ($groups as $group => $lines)
            <section class="mb-6 {{ $loop->first ? '' : 'print:break-before-page' }}">
                <h2 class="mb-2 text-2xl font-bold text-bend-teal-dark">{{ $group }}</h2>
                <x-table class="text-lg">
                    <thead><tr><th>Task</th><th>Project</th><th>Added</th><th class="text-right">Hours</th><th class="text-right">People</th></tr></thead>
                    <tbody>
                        @foreach ($lines as $line)
                            <tr class="break-inside-avoid">
                                <td class="font-semibold">
                                    @can('view-wh-periods')
                                        <a href="/work-hours/periods/{{ $period->key() }}/tasks/{{ $line['task']->id }}" class="print:hidden">{{ $line['task']->name }}</a><span class="hidden print:inline">{{ $line['task']->name }}</span>
                                    @else
                                        {{ $line['task']->name }}
                                    @endcan
                                </td>
                                <td>{{ $line['project'] }}</td>
                                <td class="whitespace-nowrap">{{ $line['added']->format('j M Y') }}</td>
                                <td class="text-right font-semibold tabular-nums">{{ $number($line['hours']) }}</td>
                                <td class="text-right tabular-nums">{{ $line['people'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            </section>
        @endforeach
    @endif
@endsection
