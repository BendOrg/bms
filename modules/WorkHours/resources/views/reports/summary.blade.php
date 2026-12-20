@extends('layouts.app')
@section('title', 'Work-hours summary '.$period->label())
@section('content')
    @include('workhours::reports.print-header', ['heading' => 'summary', 'period' => $period, 'settingsInForce' => $settingsInForce])

    <div class="print:hidden">
        <div class="flex flex-wrap items-center justify-between gap-x-6">
            <x-page-heading>Work-hours summary: {{ $period->label() }}</x-page-heading>
            {{-- Another period's summary: htmx loads it on a change; without scripting the Show button sends it. --}}
            <form method="GET" action="{{ route('wh.reports.current', [], false) }}" class="mb-4 flex items-center gap-2"
                hx-get="{{ route('wh.reports.current', [], false) }}" hx-trigger="change" hx-target="#main" hx-select="#main" hx-swap="outerHTML" hx-push-url="true">
                <x-pill-select name="period" label="Period" tone="orange">
                    @foreach ($periods as $choice)
                        <option value="{{ $choice->key() }}" @selected($choice->key() === $period->key())>{{ $choice->label() }}</option>
                    @endforeach
                </x-pill-select>
                <noscript><x-button variant="secondary" size="sm">Show</x-button></noscript>
            </form>
        </div>
        <p class="mb-4 flex flex-wrap items-center gap-3 text-sm">
            <a href="{{ route('wh.periods.unapproved', $period->key(), false) }}">Hours on unapproved tasks</a>
            <x-print-button />
        </p>
    </div>

    <x-workhours::billed-changed :billed="$billed" />

    <div class="mb-8 grid gap-4 sm:grid-cols-3 print:grid-cols-3">
        <x-stat tone="teal" label="Hours owed">@wholeHours($totals['owed'])</x-stat>
        <x-stat tone="leaf" label="Hours done">@wholeHours($totals['done'])</x-stat>
        <x-stat tone="amber" label="Hours short">@wholeHours($totals['short'])</x-stat>
    </div>

    <x-heading size="2xl" class="mb-2" id="by-group-heading">Hours done by group</x-heading>
    @if ($groups === [])
        <x-empty size="base" class="max-w-3xl">No hours have been recorded for this period.</x-empty>
    @else
        {{-- On screen each focus group, and the committee, is a header with its total, its teams folded beneath it;
             the printed copy keeps the full table (#415). A team belongs to the group header above it. --}}
        <x-pie-chart class="mb-6" :slices="$groupPie" label="Hours done by focus group" unit=" h" />
        <div class="flex max-w-2xl flex-col gap-2 print:hidden">
            @foreach ($groupBlocks as $block)
                @if ($block['teams'] === [])
                    <div class="flex items-baseline justify-between gap-3 rounded-lg border border-divider bg-surface px-4 py-2.5">
                        <span class="text-lg font-semibold">{{ $block['head']['group'] }}</span>
                        <span class="text-lg font-semibold tabular-nums">@wholeHours($block['head']['total']) h</span>
                    </div>
                @else
                    <x-fold-card>
                        <x-slot:summary>
                            <span class="flex flex-1 items-baseline justify-between gap-3">
                                <span class="text-lg font-semibold">{{ $block['head']['group'] }}</span>
                                <span class="text-lg font-semibold tabular-nums">@wholeHours($block['head']['total']) h</span>
                            </span>
                        </x-slot:summary>
                        <table class="w-full text-sm">
                            <caption class="sr-only">Hours of {{ $block['head']['group'] }} and its teams</caption>
                            <tbody>
                                @if ($block['head']['own']->toFloat() > 0)
                                    <tr><td class="py-1 text-muted">On the group itself</td><td class="py-1 text-right tabular-nums">@wholeHours($block['head']['own'])</td></tr>
                                @endif
                                @foreach ($block['teams'] as $team)
                                    <tr><td class="py-1">{{ $team['name'] }}</td><td class="py-1 text-right tabular-nums">@wholeHours($team['total'])</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </x-fold-card>
                @endif
            @endforeach
        </div>
        <x-table class="hidden max-w-2xl print:block" size="lg" labelledby="by-group-heading">
            <thead><tr><th>Group</th><th class="text-right">Its own hours</th><th class="text-right">With its teams</th></tr></thead>
            <tbody>
                @foreach ($groups as $row)
                    <tr class="break-inside-avoid">
                        <td class="{{ $row['depth'] === 1 ? 'pl-6' : ($row['depth'] >= 2 ? 'pl-12' : '') }}">{{ $row['group'] }}</td>
                        <td class="text-right tabular-nums">@wholeHours($row['own'])</td>
                        <td class="text-right font-semibold tabular-nums">@wholeHours($row['total'])</td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        <x-help class="mt-3 max-w-3xl">Hours by group include hours that reduce nobody's shortfall, such as hours done by people who neither live on a lot nor owe hours for one, or by people who owe none where housemates do not share their hours, so they can add up to more than hours done above.</x-help>
    @endif
@endsection
