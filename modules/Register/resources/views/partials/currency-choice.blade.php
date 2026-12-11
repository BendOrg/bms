{{-- The currency the owner who receives the invoices pays their work-hour bill in, dated like a signed policy.
     Other owners only show the history they kept from when they received the invoices, so a mistake can be withdrawn. --}}
@php
    $chooses = $owner->receives_invoice && $owner->owned_to === null;
    $todayChoice = $choices->first(fn ($c) => $c->effective_from->toDateString() <= $today);
    $label = fn (string $currency) => \Modules\Register\Models\CurrencyChoice::label($currency, $altCurrencyName);
@endphp
@if ($chooses || $choices->isNotEmpty())
<div class="mt-1 text-sm">
    @if ($chooses)
        @if ($todayChoice)
            <span>Work hours paid in {{ $label($todayChoice->currency) }} since {{ $todayChoice->effective_from->format('j M Y') }}</span>
        @else
            <span class="text-bend-soft">Work hours currency not recorded</span>
        @endif
    @endif
    @if ($chooses && $altCurrencyName === null)
        <span class="block text-bend-soft">The alternative currency has no name yet: set the policy setting wh.alt_currency_name.</span>
    @endif
    @if ($choices->isNotEmpty())
        <details class="mt-1">
            <summary class="cursor-pointer text-bend-teal">Currency history</summary>
            <ul class="mt-1 flex flex-col gap-1">
                @foreach ($choices as $choice)
                    <li class="flex flex-wrap items-center gap-2">
                        <span>{{ $label($choice->currency) }} from {{ $choice->effective_from->format('j M Y') }}@if ($choice->notes) ({{ $choice->notes }})@endif</span>
                        @can('edit-register')
                            @include('register::partials.withdraw', ['action' => "/register/currency-choices/{$choice->id}/withdraw", 'what' => 'the currency choice from '.$choice->effective_from->format('j M Y')])
                        @endcan
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
    @if ($chooses)
    @can('edit-register')
        <details class="mt-1" @if ($errors->has('currency') || $errors->has('effective_from')) open @endif>
            <summary class="cursor-pointer text-bend-teal">Record a currency choice</summary>
            <form method="POST" action="/register/lot-owners/{{ $owner->id }}/currency" class="mt-1 flex flex-wrap items-end gap-2">
                @csrf
                <x-input label="Pays work hours in" type="select" name="currency" required>
                    <option value="dollars">Dollars</option>
                    <option value="alternative">{{ $altCurrencyName ?? 'The alternative currency' }}</option>
                </x-input>
                <x-input label="From" type="date" name="effective_from" required :min="$owner->owned_from->toDateString()" />
                <x-input label="Notes (optional)" name="notes" maxlength="500" />
                <x-button size="sm">Record</x-button>
            </form>
        </details>
    @endcan
    @endif
</div>
@endif
