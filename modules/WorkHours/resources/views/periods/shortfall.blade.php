@extends('layouts.app')
@section('title', 'Shortfall list '.$period->label())
@section('content')
    @php
        $number = fn (float $value) => \Modules\WorkHours\Entries\RecordEntry::number($value);
        $money = fn (float $value) => '$'.number_format($value, 2);
    @endphp

    <x-page-heading>Shortfall list: {{ $period->label() }}</x-page-heading>

    <p class="mb-4 flex flex-wrap items-center gap-3 text-sm print:hidden">
        <a href="/work-hours/periods/{{ $period->key() }}">&larr; Overview</a>
        <button type="button" data-print class="cursor-pointer rounded-lg border border-bend-teal px-2.5 py-1 text-bend-teal-dark hover:bg-white print:hidden">Print</button>
    </p>

    @include('workhours::periods._billed')

    @if (! $billingOn)
        <p class="max-w-3xl text-sm text-bend-soft">Billing is switched off, so there is nothing to invoice for this period.</p>
    @elseif ($lines === [])
        <p class="max-w-3xl text-sm text-bend-soft">Nobody is short this period, so there is nothing to invoice.</p>
    @else
        <p class="mb-4 max-w-3xl text-sm text-bend-soft">Work from this list when entering invoices. Each line is one invoice.</p>
        <x-table>
            <thead>
                <tr><th>Bill to</th><th>Lot</th><th class="text-right">Hours</th><th class="text-right">Amount</th><th>Pays in</th><th>Description</th></tr>
            </thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr class="break-inside-avoid">
                        <td class="font-semibold">{{ $line->payer }}</td>
                        <td class="whitespace-nowrap">Lot {{ $line->lotNo }}</td>
                        <td class="text-right tabular-nums">{{ $number($line->hours) }}</td>
                        <td class="text-right font-semibold tabular-nums">{{ $money($line->amount) }}</td>
                        <td @class(['text-bend-soft' => $line->currency === 'not recorded'])>{{ $line->currency }}</td>
                        <td>{{ $line->description }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr class="text-lg font-bold">
                    <td class="px-3 py-2" colspan="2">Total</td>
                    <td class="px-3 py-2 text-right tabular-nums">{{ $number($hours) }}</td>
                    <td class="px-3 py-2 text-right tabular-nums">{{ $money($amount) }}</td>
                    <td></td>
                    <td></td>
                </tr>
            </tfoot>
        </x-table>
    @endif
@endsection
