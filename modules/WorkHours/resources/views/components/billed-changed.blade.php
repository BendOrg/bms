{{-- The "figures have changed since billing" notice of a billed period (#202), shown where its figures appear.
     $billed is a BilledFigures or null; $lots narrows the check to some lot numbers; $totals shows billed and live totals. --}}
@props(['billed' => null, 'lots' => null, 'totals' => true])
@if ($billed !== null && $billed->changed($lots))
    <x-flash warn>
        @if ($totals)
            The figures have changed since the period was billed on @dateLong($billed->bill->created_at). Billed: @hours($billed->bill->hours) h, {{ $billed->billedCharges->words() }}. Now: @hours($billed->liveHours) h, {{ $billed->liveCharges->words() }}.
        @else
            This period was billed on @dateLong($billed->bill->created_at), and its figures here have changed since, so they may differ from the invoice.
        @endif
    </x-flash>
@endif
