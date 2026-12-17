@extends('layouts.app')
@section('title', 'Hours on unapproved tasks '.$period->label())
@section('content')
    @php
    @endphp

    @include('workhours::reports.print-header', ['heading' => 'hours on unapproved tasks', 'period' => $period, 'settingsInForce' => $settingsInForce])

    <div class="print:hidden">
        <x-page-heading>Hours on unapproved tasks: {{ $period->label() }}</x-page-heading>
        <p class="mb-4 flex flex-wrap items-center gap-3 text-sm">
            <a href="{{ route('wh.periods.summary', $period->key(), false) }}">Work-hours summary</a>
            <x-print-button />
        </p>
    </div>

    <div class="mb-8 grid max-w-2xl gap-4 sm:grid-cols-2">
        <x-stat tone="amber" label="Hours on unapproved tasks">@hours($total)</x-stat>
        <x-stat tone="teal" label="Unapproved tasks">{{ $taskCount }}</x-stat>
    </div>

    @if ($groups === [])
        <x-empty size="base" class="max-w-3xl">No hours were recorded on unapproved tasks in this period.</x-empty>
    @else
        <x-help class="mb-4 max-w-3xl">These hours are recorded against tasks the group's convenors have not approved. Hours on these tasks count already. Approval only records that a convenor looked at the task.</x-help>
        @foreach ($groups as $group => $lines)
            <section class="mb-6 {{ $loop->first ? '' : 'print:break-before-page' }}">
                <h2 class="mb-2 text-2xl font-bold text-bend-teal-dark" id="group-{{ $loop->index }}-heading">{{ $group }}</h2>
                <x-table size="lg" labelledby="group-{{ $loop->index }}-heading">
                    <thead><tr><th>Task</th><th>Project</th><th>Added</th><th class="text-right">Hours</th><th class="text-right">People</th></tr></thead>
                    <tbody>
                        @foreach ($lines as $line)
                            <tr class="break-inside-avoid">
                                <td class="font-semibold">
                                    @can('view-wh-periods')
                                        <a href="{{ route('wh.periods.task', ['start' => $period->key(), 'task' => $line['task']->id], false) }}" class="print:hidden">{{ $line['task']->name }}</a><span class="hidden print:inline">{{ $line['task']->name }}</span>
                                    @else
                                        {{ $line['task']->name }}
                                    @endcan
                                </td>
                                <td>{{ $line['project'] }}</td>
                                <td class="whitespace-nowrap">@date($line['added'])</td>
                                <td class="text-right font-semibold tabular-nums">@hours($line['hours'])</td>
                                <td class="text-right tabular-nums">{{ $line['people'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            </section>
        @endforeach
    @endif
@endsection
