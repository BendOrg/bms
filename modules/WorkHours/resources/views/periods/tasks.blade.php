@extends('layouts.app')
@section('title', 'Tasks '.$period->label())
@section('content')
    <div class="flex flex-wrap items-center justify-between gap-x-6">
        <x-page-heading :sub="$period->label()">Tasks this period</x-page-heading>
        <div class="print:hidden"><x-workhours::period-picker :periods="$periods" :period="$period" to="tasks" /></div>
    </div>
    <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
        <x-back-link href="{{ route('wh.periods.show', $period->key(), false) }}">Hours periods</x-back-link>
    </div>
    <x-help class="mb-4 max-w-3xl">Every task this period's hours were done on, under its focus group. Open a task to see its entries. This page is for staff only; the period overview names nobody.</x-help>

    {{-- Each group folds, as on Task lists (#458). --}}
    @if ($heads !== [])
        <p class="mb-3 print:hidden"><x-button type="button" variant="secondary" size="sm" data-sections-toggle>Open all</x-button></p>
    @endif
    @forelse ($heads as $head)
        <x-collapsible-section id="group-{{ $head['id'] }}">
        <x-slot:summary>@hours($head['total']) h, {{ trans_choice(':count task|:count tasks', count($head['tasks'])) }}</x-slot:summary>
        <x-slot:heading>{{ $head['head'] }}</x-slot:heading>
        <x-table label="Tasks in {{ $head['head'] }}">
            <thead>
                <tr><th>Task</th><th class="text-right">Hours</th><th class="text-right">Entries</th></tr>
            </thead>
            <tbody>
                @foreach ($head['tasks'] as $line)
                    <tr>
                        <td><x-workhours::task-lines :task="$line['task']" :place="$line['place']" :href="route('wh.periods.task', [$period->key(), $line['task']->id], false)" /></td>
                        <td class="text-right tabular-nums">@hours($line['hours'])</td>
                        <td class="text-right tabular-nums">{{ $line['entries'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        </x-collapsible-section>
    @empty
        <x-empty>No hours count in this period.</x-empty>
    @endforelse
@endsection
