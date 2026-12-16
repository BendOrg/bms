@extends('layouts.app')
@section('title', 'Work hours '.$period->label())
@section('content')
    @php
    @endphp

    <x-page-heading>Work hours: {{ $period->label() }}</x-page-heading>

    @if ($version !== null)
        <p class="mb-2 text-sm text-bend-soft">
            @can('see-policies')
                <a href="{{ route('core.policies.versions.show', ['key' => $version->policy->key, 'number' => $version->number], false) }}">{{ $version->policy->title }}, version {{ $version->number }}, in effect from @dateLong($version->in_effect_from)</a>
            @else
                {{ $version->policy->title }}, version {{ $version->number }}, in effect from @dateLong($version->in_effect_from)
            @endcan
            @unless ($period->isStored()) (not started yet) @endunless
        </p>
    @endif

    <p class="mb-4 flex flex-wrap items-center gap-3 text-sm print:hidden">
        @if ($previous !== null)<a href="{{ route('wh.periods.show', $previous->key(), false) }}">&larr; {{ $previous->label() }}</a>@endif
        <a href="{{ route('wh.periods.show', $next->key(), false) }}">{{ $next->label() }} &rarr;</a>
        @if ($billingOn)<a href="{{ route('wh.periods.shortfall', $period->key(), false) }}" class="font-semibold">Shortfall list</a>@endif
        @can('view-wh-reports')
            <a href="{{ route('wh.periods.unapproved', $period->key(), false) }}">Hours on unapproved tasks: <span class="font-semibold tabular-nums">@hours($unapprovedTotal)</span></a>
            <a href="{{ route('wh.periods.summary', $period->key(), false) }}">GM summary</a>
        @endcan
        <a href="{{ route('wh.periods.doubles', $period->key(), false) }}">Possible doubles: <span class="font-semibold tabular-nums">{{ $doublesWaiting }}</span></a>
        <button type="button" data-print class="cursor-pointer rounded-lg border border-bend-teal px-2.5 py-1 text-bend-teal-dark hover:bg-white print:hidden">Print</button>
    </p>

    @unless ($billingOn)
        <p class="mb-4 max-w-3xl text-sm text-bend-soft">Billing is switched off, so no amounts are shown and there is no shortfall list.</p>
    @endunless

    <div class="mb-6 grid max-w-4xl gap-3 sm:grid-cols-2 {{ $billingOn ? 'lg:grid-cols-4' : 'lg:grid-cols-3' }} print:grid-cols-4">
        <x-card tone="teal"><p class="text-sm text-bend-soft">Hours owed</p><p class="text-3xl font-bold tabular-nums">@hours($totals['owed'])</p></x-card>
        <x-card tone="leaf"><p class="text-sm text-bend-soft">Hours done</p><p class="text-3xl font-bold tabular-nums">@hours($totals['done'])</p></x-card>
        <x-card tone="amber"><p class="text-sm text-bend-soft">Hours short</p><p class="text-3xl font-bold tabular-nums">@hours($totals['short'])</p></x-card>
        @if ($billingOn)
            <x-card tone="orange"><p class="text-sm text-bend-soft">To invoice</p><p class="text-3xl font-bold tabular-nums">@money($totals['amount'])</p></x-card>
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
                                <span class="text-bend-soft tabular-nums">(@hours($person->done) of @hours($person->owed))</span>
                                @foreach ($person->notes as $note)
                                    <span class="block text-xs text-bend-soft">{{ ucfirst(\Modules\WorkHours\Obligations\ObligationWords::note($note)) }}</span>
                                @endforeach
                            </p>
                        @endforeach
                        @foreach ($line->notes as $note)
                            <p class="text-xs text-bend-soft">{{ ucfirst(\Modules\WorkHours\Obligations\ObligationWords::note($note)) }}</p>
                        @endforeach
                    </td>
                    <td class="text-right tabular-nums">@hours($line->owed)</td>
                    <td class="text-right tabular-nums">@hours($line->done)</td>
                    <td class="text-right font-semibold tabular-nums">@hours($line->short)</td>
                    @if ($billingOn)
                        <td class="text-right tabular-nums">@if ($line->amount > 0)@money($line->amount)@endif</td>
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
