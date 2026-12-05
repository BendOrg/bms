@extends('layouts.app')
@section('title', 'Work-hours summary '.$period->label())
@section('content')
    @php
        $number = fn (float $value) => \Modules\WorkHours\Entries\RecordEntry::number($value);
        $money = fn (float $value) => '$'.number_format($value, 2);
    @endphp

    @include('workhours::reports.print-header', ['heading' => 'summary', 'period' => $period, 'settingsInForce' => $settingsInForce])

    <div class="print:hidden">
        <x-page-heading>Work-hours summary: {{ $period->label() }}</x-page-heading>
        <p class="mb-4 flex flex-wrap items-center gap-3 text-sm">
            <a href="/work-hours/periods/{{ $period->key() }}/unapproved">Hours on unapproved tasks</a>
            <button type="button" data-print class="cursor-pointer rounded-lg border border-bend-teal px-2.5 py-1 text-bend-teal-dark hover:bg-white">Print</button>
        </p>
    </div>

    <div class="mb-8 grid gap-4 sm:grid-cols-2 {{ $billingOn ? 'lg:grid-cols-5' : 'lg:grid-cols-3' }} print:grid-cols-3">
        <x-card tone="teal" class="min-w-0"><p class="text-lg text-bend-soft">Hours owed</p><p class="text-4xl font-bold tabular-nums sm:text-5xl lg:text-6xl">{{ $number($totals['owed']) }}</p></x-card>
        <x-card tone="leaf" class="min-w-0"><p class="text-lg text-bend-soft">Hours done</p><p class="text-4xl font-bold tabular-nums sm:text-5xl lg:text-6xl">{{ $number($totals['done']) }}</p></x-card>
        <x-card tone="amber" class="min-w-0"><p class="text-lg text-bend-soft">Hours short</p><p class="text-4xl font-bold tabular-nums sm:text-5xl lg:text-6xl">{{ $number($totals['short']) }}</p></x-card>
        @if ($billingOn)
            <x-card tone="amber" class="min-w-0"><p class="text-lg text-bend-soft">Lots short</p><p class="text-4xl font-bold tabular-nums sm:text-5xl lg:text-6xl">{{ $lotsShort }}</p></x-card>
            <x-card tone="orange" class="min-w-0"><p class="text-lg text-bend-soft">To invoice</p><p class="text-4xl font-bold tabular-nums sm:text-5xl lg:text-6xl">{{ $money($totals['amount']) }}</p></x-card>
        @endif
    </div>

    <h2 class="mb-2 text-2xl font-bold text-bend-teal-dark">Hours done by group</h2>
    @if ($groups === [])
        <p class="max-w-3xl text-bend-soft">No hours have been recorded for this period.</p>
    @else
        <x-table class="max-w-2xl text-lg">
            <thead><tr><th>Group</th><th class="text-right">Hours</th></tr></thead>
            <tbody>
                @foreach ($groups as $group => $hours)
                    <tr class="break-inside-avoid"><td>{{ $group }}</td><td class="text-right font-semibold tabular-nums">{{ $number($hours) }}</td></tr>
                @endforeach
            </tbody>
        </x-table>
        <p class="mt-3 max-w-3xl text-sm text-bend-soft">Hours by group include hours that do not reduce anyone's shortfall, such as hours done by people who owe none, so they can add up to more than hours done above.</p>
    @endif
@endsection
