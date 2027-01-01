{{-- The period's billing mark (#202): what was billed, how the live figures differ, and the mark and withdraw forms.
     The lines as billed keep their recipient (#191); the live lines read who receives the bills today.
     $figures is the BilledFigures, or null when the period is not billed. `page` is the page the mark form comes back to. --}}
@if ($figures !== null)
    <x-flash>Billed on @dateLong($figures->bill->created_at) by {{ $figures->bill->billedBy?->name }}: @hours($figures->bill->hours) h, {{ $figures->billedCharges->words() }}. The period's hours, entries and exemptions cannot change while it is marked billed.</x-flash>
    {{-- Figures only, payer by id: a name or a description reworded is no change (#331). --}}
    @if ($figures->changed())
        <x-flash warn>The figures have changed since the period was billed. Billed: @hours($figures->bill->hours) h, {{ $figures->billedCharges->words() }}. Now: @hours($figures->liveHours) h, {{ $figures->liveCharges->words() }}.</x-flash>
        <details class="mb-4 max-w-3xl text-sm">
            <summary class="cursor-pointer font-semibold">The lines as billed</summary>
            <x-table label="The lines as billed">
                <thead><tr><th>Bill to</th><th>Lot</th><th class="text-right">Hours</th><th class="text-right">Amount</th><th>Pays in</th><th>Description</th></tr></thead>
                <tbody>
                    @foreach ($figures->bill->lines as $line)
                        <tr><td>{{ $line->payer }}</td><td>Lot {{ $line->lot_no }}</td><td class="text-right tabular-nums">@hours($line->hours)</td><td class="text-right tabular-nums">{{ $line->charge() }}</td><td>{{ $line->currency }}</td><td>{{ $line->description }}</td></tr>
                    @endforeach
                </tbody>
            </x-table>
        </details>
    @endif
    @if ($mayBill)
        <div class="mb-4 flex flex-wrap gap-2 print:hidden">
            <x-dialog id="withdraw-billing-mark" title="Withdraw the billing mark" trigger="Withdraw the billing mark" button>
                <form method="POST" action="{{ route('wh.period-bills.withdraw', $figures->bill->id, false) }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="dialog" value="withdraw-billing-mark">
                    <input type="hidden" name="page" value="{{ $page ?? 'shortfall' }}">
                    <x-field name="reason" personal-note label="Reason for withdrawing the billing mark" maxlength="255" required full :old="false" :returned="old('dialog') === 'withdraw-billing-mark'" />
                    <x-form-actions>
                        <x-button variant="danger" size="sm">Withdraw the billing mark</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
        </div>
    @endif
@elseif ($mayBill && $billingOn && $ended)
    <form method="POST" action="{{ route('wh.periods.bill', $period->key(), false) }}" class="mb-4 flex flex-wrap items-center gap-3 print:hidden">
        @csrf
        <input type="hidden" name="page" value="{{ $page ?? 'shortfall' }}">
        <x-button>Mark the period billed</x-button>
        <x-help as="span" class="max-w-xl">Once the invoices are entered: this stores the list as it is now and stops the period's figures changing.</x-help>
    </form>
@endif
