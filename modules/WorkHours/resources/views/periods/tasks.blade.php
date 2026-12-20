@extends('layouts.app')
@section('title', 'Tasks '.$period->label())
@section('content')
    <div class="flex flex-wrap items-center justify-between gap-x-6">
        <x-page-heading>Tasks this period: {{ $period->label() }}</x-page-heading>
        <div class="print:hidden"><x-workhours::period-picker :periods="$periods" :period="$period" to="tasks" /></div>
    </div>
    <p class="mb-4 flex flex-wrap items-center gap-3 text-sm print:hidden">
        <x-back-link href="{{ route('wh.periods.show', $period->key(), false) }}">Period overview</x-back-link>
    </p>
    <x-help class="mb-4 max-w-3xl">Every task this period's hours were done on, under its focus group. Open a task to see its entries. This page is for staff only; the GM reports name nobody.</x-help>

    @forelse ($heads as $head)
        <x-heading size="2xl" class="mb-2 mt-6">{{ $head['head'] }}: @hours($head['total']) h</x-heading>
        <x-table label="Tasks in {{ $head['head'] }}">
            <thead>
                <tr><th>Task</th><th class="text-right">Hours</th><th class="text-right">Entries</th></tr>
            </thead>
            <tbody>
                @foreach ($head['tasks'] as $line)
                    <tr>
                        <td><a href="{{ route('wh.periods.task', [$period->key(), $line['task']->id], false) }}">{{ $line['path'] }}</a></td>
                        <td class="text-right tabular-nums">@hours($line['hours'])</td>
                        <td class="text-right tabular-nums">{{ $line['entries'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @empty
        <x-empty>No hours count in this period.</x-empty>
    @endforelse
@endsection
