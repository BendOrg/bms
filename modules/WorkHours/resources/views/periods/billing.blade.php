{{-- What to invoice each payer over all their lots, and what organisations may invoice Bend (#467). $billing is a
     Reports\Billing; $figures the BilledFigures of a billed period, or null. --}}
@extends('layouts.app')
@section('title', 'Billing '.$period->label())
@section('content')
    <div class="flex flex-wrap items-center justify-between gap-x-6">
        <x-page-heading :sub="$period->label()">Work hours billing</x-page-heading>
        <div class="print:hidden"><x-workhours::period-picker :periods="$periods" :period="$period" to="billing" /></div>
    </div>
    <x-print-header>Period {{ $period->label() }} (@date($period->start) to @date($period->end)).</x-print-header>

    <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
        <x-back-link href="{{ route('wh.periods.show', $period->key(), false) }}">Period overview</x-back-link>
        <x-print-button />
    </div>

    @if (! $billingOn)
        <x-help class="max-w-3xl">Billing is switched off, so there is nothing to invoice for this period.</x-help>
    @else
        @unless ($ended)
            <x-flash warn>This period runs until @dateLong($period->end), so these figures still change.</x-flash>
        @endunless
        @include('workhours::periods._billed', ['page' => 'billing'])

        <x-section-heading id="to-invoice" class="mt-2">Bend invoices</x-section-heading>
        @if ($billing->payers === [])
            <x-empty>Nobody has anything to pay for this period.</x-empty>
        @else
            <x-help class="mb-2 max-w-3xl">One invoice for each person or organisation below, with a line for each lot.</x-help>
            <x-workhours::alternative-note :charges="$billing->charges" class="max-w-3xl" />
            @if ($billing->lacksCurrency())
                <x-help class="mb-4 max-w-3xl">"Not recorded" counts as dollars. Record what an owner pays in on the lot's page, next to "Work hours paid in", from @dateLong($period->start) or earlier.</x-help>
            @endif
            @foreach ($billing->payers as $bill)
                <x-collapsible-section open level="3" class="break-inside-avoid">
                    <x-slot:heading>{{ $bill->payer }}</x-slot:heading>
                    <x-slot:summary>@hours($bill->hours) h, <strong class="text-base">{{ $bill->charges->words() }}</strong></x-slot:summary>
                    <x-table label="Invoice for {{ $bill->payer }}">
                        <thead><tr><th>Lot</th><th>Description</th><th>Pays in</th><th class="text-right">Hours</th><th class="text-right">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($bill->lines as $line)
                                <tr>
                                    <td class="whitespace-nowrap">Lot {{ $line->lotNo }}</td>
                                    <td>{{ ucfirst($line->description) }}</td>
                                    <td @class(['text-muted' => $line->currency === 'not recorded'])>{{ $line->currency }}</td>
                                    <td class="text-right tabular-nums">@hours($line->hours)</td>
                                    <td class="text-right tabular-nums">{{ $line->charge() }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr><td colspan="3">To invoice</td><td class="text-right tabular-nums">@hours($bill->hours)</td><td class="text-right tabular-nums">{{ $bill->charges->words() }}</td></tr></tfoot>
                    </x-table>
                </x-collapsible-section>
            @endforeach
            <p class="mb-6 font-semibold">In all: {{ $billing->charges->words() }}</p>
        @endif

        <x-section-heading id="to-pay">Organisations invoice Bend</x-section-heading>
        @if ($billing->passOns === [])
            <x-empty>Nothing is passed on for this period.</x-empty>
        @else
            <x-help class="mb-2 max-w-3xl">What Bend pays out for hours worked. Tell each organisation the total, so they can invoice Bend.</x-help>
            @foreach ($billing->passOns as $bill)
                <x-collapsible-section open level="3" tone="teal" class="break-inside-avoid">
                    <x-slot:heading>{{ $bill->to !== '' ? $bill->to : 'Nobody named in the policy' }}</x-slot:heading>
                    <x-slot:summary>@if ($bill->hours !== null)@hours($bill->hours) h, @endif<strong class="text-base">@money($bill->amount)</strong></x-slot:summary>
                    <x-table label="Hours worked, for {{ $bill->to }}">
                        <thead><tr><th>Lot</th><th>Paid for by</th><th class="text-right">Hours worked</th><th class="text-right">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($bill->lots as $line)
                                <tr>
                                    <td class="whitespace-nowrap">Lot {{ $line->lot->lotNo }}</td>
                                    <td>{{ $line->billTo }}</td>
                                    <td class="text-right tabular-nums">@hours($line->passOnHours)</td>
                                    <td class="text-right tabular-nums">@money($line->passOn)</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr><td colspan="2">To invoice to Bend</td><td class="text-right tabular-nums">@hours($bill->hours)</td><td class="text-right tabular-nums">@money($bill->amount)</td></tr></tfoot>
                    </x-table>
                </x-collapsible-section>
            @endforeach
        @endif
    @endif
@endsection
