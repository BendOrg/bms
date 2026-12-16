{{-- The period's billing mark (#202): what was billed, how the live figures differ, and the mark and withdraw forms.
     The lines as billed keep their recipient (#191); the live lines read who receives the bills today. --}}
@php
    $liveRows = array_map(fn ($l) => [$l->payer, $l->lotNo, round($l->hours, 2), round($l->amount, 2), $l->description, $l->currency], $lines);
    $billedRows = $bill?->lines->map(fn ($l) => [$l->payer, $l->lot_no, round($l->hours, 2), round($l->amount, 2), $l->description, $l->currency])->all() ?? [];
    // A line billed before recipients were stamped (#191) has none, and only its name is compared.
    $recipientMoved = $bill !== null && $bill->lines->contains(fn ($l, $i) => $l->payer_contact_id !== null && ($lines[$i] ?? null)?->payerContactId !== $l->payer_contact_id);
    $changed = $bill !== null && ($liveRows !== $billedRows || $recipientMoved);
@endphp

@if ($errors->has('bill') || $errors->has('reason'))
    <x-flash warn>{{ $errors->first('bill') ?: $errors->first('reason') }}</x-flash>
@endif

@if ($bill !== null)
    <x-flash>Billed on @dateLong($bill->created_at) by {{ $bill->billedBy?->name }}: @hours($bill->hours) h, @money($bill->amount). The period's hours, entries and exemptions cannot change while it is marked billed.</x-flash>
    @if ($changed)
        <x-flash warn>The figures have changed since the period was billed. Billed: @hours($bill->hours) h, @money($bill->amount). Now: @hours($hours) h, @money($amount).</x-flash>
        <details class="mb-4 max-w-3xl text-sm">
            <summary class="cursor-pointer font-semibold">The lines as billed</summary>
            <x-table>
                <thead><tr><th>Bill to</th><th>Lot</th><th class="text-right">Hours</th><th class="text-right">Amount</th><th>Pays in</th><th>Description</th></tr></thead>
                <tbody>
                    @foreach ($bill->lines as $line)
                        <tr><td>{{ $line->payer }}</td><td>Lot {{ $line->lot_no }}</td><td class="text-right tabular-nums">@hours($line->hours)</td><td class="text-right tabular-nums">@money($line->amount)</td><td>{{ $line->currency }}</td><td>{{ $line->description }}</td></tr>
                    @endforeach
                </tbody>
            </x-table>
        </details>
    @endif
    @if ($mayBill)
        <form method="POST" action="{{ route('wh.period-bills.withdraw', $bill->id, false) }}" class="mb-4 flex flex-wrap items-end gap-3 print:hidden">
            @csrf
            <x-field name="reason" personal-note label="Reason for withdrawing the billing mark" maxlength="255" required :error="null" :old="false" />
            <x-button variant="secondary">Withdraw the billing mark</x-button>
        </form>
    @endif
@elseif ($mayBill && $billingOn && $ended)
    <form method="POST" action="{{ route('wh.periods.bill', $period->key(), false) }}" class="mb-4 flex flex-wrap items-center gap-3 print:hidden">
        @csrf
        <x-button>Mark the period billed</x-button>
        <span class="max-w-xl text-sm text-bend-soft">Once the invoices are entered: this stores the list as it is now and stops the period's figures changing.</span>
    </form>
@endif
