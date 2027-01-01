@extends('layouts.app')
@section('title', 'Work hours '.$period->label())
@section('content')
    <div class="flex flex-wrap items-center justify-between gap-x-6">
        <x-page-heading :sub="$period->label()">Work hours</x-page-heading>
        <div class="print:hidden"><x-workhours::period-picker :periods="$periods" :period="$period" to="overview" /></div>
    </div>
    <x-print-header>Period {{ $period->label() }} (@date($period->start) to @date($period->end)).</x-print-header>

    @if ($version !== null)
        <x-help class="mb-2">
            @can('see-policies')
                <a href="{{ route('core.policies.versions.show', ['key' => $version->policy->key, 'number' => $version->number], false) }}">{{ $version->policy->title }}, version {{ $version->number }}, in effect from @dateLong($version->in_effect_from)</a>
            @else
                {{ $version->policy->title }}, version {{ $version->number }}, in effect from @dateLong($version->in_effect_from)
            @endcan
            @unless ($period->isStored()) (not started yet) @endunless
        </x-help>
    @endif

    <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
        @if ($billingOn)<x-button variant="secondary" size="sm" href="{{ route('wh.periods.shortfall', $period->key(), false) }}">Shortfall list</x-button>@endif
        @can('view-wh-billing')
            @if ($billingOn)<x-button variant="secondary" size="sm" href="{{ route('wh.periods.billing', $period->key(), false) }}">Billing</x-button>@endif
        @endcan
        <x-button variant="secondary" size="sm" href="{{ route('wh.periods.tasks', $period->key(), false) }}">Tasks this period</x-button>
        @can('view-wh-households')
            <x-button variant="secondary" size="sm" href="{{ route('wh.periods.households', $period->key(), false) }}">Tasks by household</x-button>
        @endcan
        <x-button variant="secondary" size="sm" href="{{ route('wh.periods.doubles', $period->key(), false) }}">Possible doubles <x-badge :kind="$doublesWaiting > 0 ? 'warn' : 'muted'">{{ $doublesWaiting }}</x-badge></x-button>
        @can('view-wh-reports')
            <x-button variant="secondary" size="sm" href="{{ route('wh.periods.summary', $period->key(), false) }}">GM summary</x-button>
        @endcan
        <x-print-button class="ml-auto" />
    </div>

    <x-workhours::billed-changed :billed="$billed" />

    @unless ($billingOn)
        <x-help class="mb-4 max-w-3xl">Billing is switched off, so no amounts are shown and there is no shortfall list.</x-help>
    @endunless

    <div class="mb-6 grid max-w-4xl gap-3 sm:grid-cols-2 {{ match (true) { ! $billingOn => 'lg:grid-cols-3', $totals['passOn'] > 0 => 'lg:grid-cols-5', default => 'lg:grid-cols-4' } }} {{ $totals['passOn'] > 0 ? 'print:grid-cols-5' : 'print:grid-cols-4' }}">
        <x-stat tone="teal" label="Hours owed" size="md">@hours($totals['owed'])</x-stat>
        <x-stat tone="leaf" label="Hours done" size="md">@hours($totals['done'])</x-stat>
        <x-stat tone="amber" label="Hours short" size="md">@hours($totals['short'])</x-stat>
        @if ($billingOn)
            <x-stat tone="orange" label="To invoice" size="md">@foreach ($charges->parts() as $part)<span class="block">{{ $part }}</span>@endforeach</x-stat>
            @if ($totals['passOn'] > 0)
                <x-stat tone="teal" label="Pass on to {{ $overview->passOnTo() }}" size="md">@money($totals['passOn'])</x-stat>
            @endif
        @endif
    </div>

    <x-workhours::alternative-note :$charges />

    <x-table label="Hours by household">
        <thead>
            <tr>
                <th>Lot</th><th>People</th><th class="text-right">Owed</th><th class="text-right">Done</th><th class="text-right">Short</th>
                @if ($billingOn)<th class="text-right">Amount</th><th>Bill to</th>@endif
            </tr>
        </thead>
        <tbody>
            @foreach ($overview->lots as $line)
                <tr class="break-inside-avoid">
                    <td class="whitespace-nowrap font-semibold">Lot {{ $line->lot->lotNo }}</td>
                    <td>
                        @if ($line->people === [])
                            <span class="text-muted">{{ $line->nobodyLabel() }}</span>
                        @endif
                        @if (count($line->households()) > 1)
                            @foreach ($line->households($householdLabels) as $household)
                                <div class="mb-3">
                                    <p class="font-semibold">
                                        Household {{ $household->label }}
                                        <span class="font-normal text-muted tabular-nums">@hours($household->done) of @hours($household->owed) h{{ $household->missing > 0 || $household->over > 0 ? ',' : '' }}</span>
                                        @if ($household->missing > 0)
                                            <span class="tabular-nums">@hours($household->missing) h missing</span>
                                        @elseif ($household->over > 0)
                                            <span class="font-normal text-muted tabular-nums">@hours($household->over) h over</span>
                                        @endif
                                    </p>
                                    @foreach ($household->people as $person)
                                        <x-workhours::person-hours :$person :$seesDecisions />
                                    @endforeach
                                </div>
                            @endforeach
                            @foreach ($line->outsideHouseholds() as $person)
                                <x-workhours::person-hours :$person :$seesDecisions />
                            @endforeach
                            @if ($line->householdsCountApart())
                                <p class="text-xs text-muted">Each household counts on its own: hours over in one do not help another.</p>
                            @endif
                        @else
                            @foreach ($line->people as $person)
                                <x-workhours::person-hours :$person :$seesDecisions />
                            @endforeach
                        @endif
                        @foreach ($line->notes as $note)
                            <p class="text-xs text-muted">{{ ucfirst($note->words()) }}</p>
                        @endforeach
                    </td>
                    <td class="text-right tabular-nums">@hours($line->owed)</td>
                    <td class="text-right tabular-nums">@hours($line->done)</td>
                    <td class="text-right font-semibold tabular-nums">@hours($line->short)</td>
                    @if ($billingOn)
                        <td class="text-right tabular-nums">@if ($line->amount > 0){{ ($lotCharges[$line->lot->lotNo] ?? $charges)->words() }}@endif</td>
                        <td>
                            {{ $line->billTo }}
                            @if ($line->showsPayerCurrency())
                                <p class="text-xs text-muted">pays in {{ $line->payerCurrency }}</p>
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </x-table>
@endsection
