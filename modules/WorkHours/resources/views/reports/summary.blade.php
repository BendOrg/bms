@extends('layouts.app')
@section('title', 'Work-hours summary '.$period->label())
@section('content')
    @include('workhours::reports.print-header', ['heading' => 'summary', 'period' => $period, 'settingsInForce' => $settingsInForce])

    <div class="print:hidden">
        <x-page-heading>Work-hours summary: {{ $period->label() }}</x-page-heading>
        <p class="mb-4 flex flex-wrap items-center gap-3 text-sm">
            <a href="{{ route('wh.periods.unapproved', $period->key(), false) }}">Hours on unapproved tasks</a>
            <x-print-button />
        </p>
    </div>

    <x-workhours::billed-changed :billed="$billed" />

    <div class="mb-8 grid gap-4 sm:grid-cols-2 {{ $billingOn ? 'lg:grid-cols-5' : 'lg:grid-cols-3' }} print:grid-cols-3">
        <x-stat tone="teal" label="Hours owed">@hours($totals['owed'])</x-stat>
        <x-stat tone="leaf" label="Hours done">@hours($totals['done'])</x-stat>
        <x-stat tone="amber" label="Hours short">@hours($totals['short'])</x-stat>
        @if ($billingOn)
            <x-stat tone="amber" label="Lots short">{{ $lotsShort }}</x-stat>
            <x-stat tone="orange" label="To invoice">@money($totals['amount'])</x-stat>
        @endif
    </div>

    <x-heading size="2xl" class="mb-2" id="by-group-heading">Hours done by group</x-heading>
    @if ($groups === [])
        <x-empty size="base" class="max-w-3xl">No hours have been recorded for this period.</x-empty>
    @else
        <x-table class="max-w-2xl" size="lg" labelledby="by-group-heading">
            <thead><tr><th>Group</th><th class="text-right">Its own hours</th><th class="text-right">With its teams</th></tr></thead>
            <tbody>
                @foreach ($groups as $row)
                    <tr class="break-inside-avoid">
                        <td class="{{ $row['depth'] === 1 ? 'pl-6' : ($row['depth'] >= 2 ? 'pl-12' : '') }}">{{ $row['group'] }}</td>
                        <td class="text-right tabular-nums">@hours($row['own'])</td>
                        <td class="text-right font-semibold tabular-nums">@hours($row['total'])</td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        <x-help class="mt-3 max-w-3xl">Hours by group include hours that reduce nobody's shortfall, such as hours done by people who neither live on a lot nor owe hours for one, or by people who owe none where housemates do not share their hours, so they can add up to more than hours done above.</x-help>
    @endif
@endsection
