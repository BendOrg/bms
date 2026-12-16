@extends('layouts.app')
@section('title', 'Work hours '.$period->label())
@section('content')
    @php
        $number = fn (float $value) => \Modules\WorkHours\Entries\RecordEntry::number($value);
        $money = fn (float $value) => '$'.number_format($value, 2);
    @endphp

    <x-page-heading>Work hours: {{ $period->label() }}</x-page-heading>

    @if ($version !== null)
        <p class="mb-2 text-sm text-bend-soft">
            @can('see-policies')
                <a href="/policies/{{ $version->policy->key }}/versions/{{ $version->number }}">{{ $version->policy->title }}, version {{ $version->number }}, in effect from {{ $version->in_effect_from->format('j F Y') }}</a>
            @else
                {{ $version->policy->title }}, version {{ $version->number }}, in effect from {{ $version->in_effect_from->format('j F Y') }}
            @endcan
            @unless ($period->isStored()) (not started yet) @endunless
        </p>
    @endif

    <p class="mb-4 flex flex-wrap items-center gap-3 text-sm print:hidden">
        @if ($previous !== null)<a href="/work-hours/periods/{{ $previous->key() }}">&larr; {{ $previous->label() }}</a>@endif
        <a href="/work-hours/periods/{{ $next->key() }}">{{ $next->label() }} &rarr;</a>
        @if ($billingOn)<a href="/work-hours/periods/{{ $period->key() }}/shortfall" class="font-semibold">Shortfall list</a>@endif
        @can('view-wh-reports')
            <a href="/work-hours/periods/{{ $period->key() }}/unapproved">Hours on unapproved tasks: <span class="font-semibold tabular-nums">{{ $number($unapprovedTotal) }}</span></a>
            <a href="/work-hours/periods/{{ $period->key() }}/summary">GM summary</a>
        @endcan
        <a href="/work-hours/periods/{{ $period->key() }}/doubles">Possible doubles: <span class="font-semibold tabular-nums">{{ $doublesWaiting }}</span></a>
        <button type="button" data-print class="cursor-pointer rounded-lg border border-bend-teal px-2.5 py-1 text-bend-teal-dark hover:bg-white print:hidden">Print</button>
    </p>

    @unless ($billingOn)
        <p class="mb-4 max-w-3xl text-sm text-bend-soft">Billing is switched off, so no amounts are shown and there is no shortfall list.</p>
    @endunless

    <div class="mb-6 grid max-w-4xl gap-3 sm:grid-cols-2 {{ $billingOn ? 'lg:grid-cols-4' : 'lg:grid-cols-3' }} print:grid-cols-4">
        <x-card tone="teal"><p class="text-sm text-bend-soft">Hours owed</p><p class="text-3xl font-bold tabular-nums">{{ $number($totals['owed']) }}</p></x-card>
        <x-card tone="leaf"><p class="text-sm text-bend-soft">Hours done</p><p class="text-3xl font-bold tabular-nums">{{ $number($totals['done']) }}</p></x-card>
        <x-card tone="amber"><p class="text-sm text-bend-soft">Hours short</p><p class="text-3xl font-bold tabular-nums">{{ $number($totals['short']) }}</p></x-card>
        @if ($billingOn)
            <x-card tone="orange"><p class="text-sm text-bend-soft">To invoice</p><p class="text-3xl font-bold tabular-nums">{{ $money($totals['amount']) }}</p></x-card>
        @endif
    </div>

    <x-table>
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
                            <span class="text-bend-soft">{{ $line->kind === \Modules\WorkHours\Obligations\LotKind::Organisation ? 'Owned by an organisation' : 'Nobody' }}</span>
                        @endif
                        @foreach ($line->people as $person)
                            <p>
                                {{ $person->name }}
                                <span class="text-bend-soft tabular-nums">({{ $number($person->done) }} of {{ $number($person->owed) }})</span>
                                @foreach ($person->notes as $note)
                                    <span class="block text-xs text-bend-soft">{{ ucfirst($note) }}</span>
                                @endforeach
                            </p>
                        @endforeach
                        @foreach ($line->notes as $note)
                            <p class="text-xs text-bend-soft">{{ ucfirst($note) }}</p>
                        @endforeach
                    </td>
                    <td class="text-right tabular-nums">{{ $number($line->owed) }}</td>
                    <td class="text-right tabular-nums">{{ $number($line->done) }}</td>
                    <td class="text-right font-semibold tabular-nums">{{ $number($line->short) }}</td>
                    @if ($billingOn)
                        <td class="text-right tabular-nums">{{ $line->amount > 0 ? $money($line->amount) : '' }}</td>
                        <td>
                            {{ $line->billTo }}
                            @if ($line->payerCurrency !== null && $line->amount > 0 && $line->mode !== \Modules\WorkHours\Obligations\BillMode::EachHousehold)
                                <p class="text-xs text-bend-soft">pays in {{ $line->payerCurrency }}</p>
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </x-table>
@endsection
