@extends('layouts.app')
@section('title', 'Shortfall list '.$period->label())
@section('content')
    <div class="flex flex-wrap items-center justify-between gap-x-6">
        <x-page-heading :sub="$period->label()">Shortfall list</x-page-heading>
        <div class="print:hidden"><x-workhours::period-picker :periods="$periods" :period="$period" to="shortfall" /></div>
    </div>
    <x-print-header>Period {{ $period->label() }} (@date($period->start) to @date($period->end)).</x-print-header>

    <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
        <x-back-link href="{{ route('wh.periods.show', $period->key(), false) }}">Overview</x-back-link>
        <x-print-button />
    </div>

    @include('workhours::periods._billed')

    @if (! $billingOn)
        <x-help class="max-w-3xl">Billing is switched off, so there is nothing to invoice for this period.</x-help>
    @elseif ($lines === [])
        <x-help class="max-w-3xl">Nobody is short this period, so there is nothing to invoice.</x-help>
    @else
        <x-help class="mb-4 max-w-3xl">Work from this list when entering invoices. Each line is one lot's bill.@can('view-wh-billing') To see each payer's lots together, open <a href="{{ route('wh.periods.billing', $period->key(), false) }}">Work hours billing</a>.@endcan</x-help>
        <x-workhours::alternative-note :$charges />
        <x-table label="Shortfall lines">
            <thead>
                <tr><th>Bill to</th><th>Lot</th><th class="text-right">Hours</th><th class="text-right">Amount</th><th>Pays in</th><th>Description</th></tr>
            </thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr class="break-inside-avoid">
                        <td class="font-semibold">{{ $line->payer }}</td>
                        <td class="whitespace-nowrap">Lot {{ $line->lotNo }}</td>
                        <td class="text-right tabular-nums">@hours($line->hours)</td>
                        <td class="text-right font-semibold tabular-nums">{{ $line->charge() }}</td>
                        <td @class(['text-muted' => $line->currency === 'not recorded'])>{{ $line->currency }}</td>
                        <td>{{ $line->description }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="2">Total</td>
                    <td class="text-right tabular-nums">@hours($hours)</td>
                    <td class="text-right tabular-nums">{{ $charges->words() }}</td>
                    <td></td>
                    <td></td>
                </tr>
            </tfoot>
        </x-table>
    @endif
@endsection
