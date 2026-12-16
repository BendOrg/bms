{{-- Slot register.lot.owner: the currency the owner who receives the invoices pays their work-hour bill in, dated
     like a signed policy, as one line of the owner's fact sheet. Other owners only show the history they kept from
     when they received the invoices, so a mistake can be withdrawn. Every owner, past ones too: an earlier period's
     bill may still go to them. --}}
@php
    $chooses = $owner->receives_invoice && $owner->hasNotEndedBy($today);
    $todayChoice = $choices->first(fn ($c) => $c->effective_from->toDateString() <= $today);
    $label = fn (string $currency) => \Modules\WorkHours\Models\CurrencyChoice::label($currency, $altCurrencyName);
    $dialog = "currency-{$owner->id}";
@endphp
@if ($chooses || $choices->isNotEmpty())
<x-fact label="Work hours paid in">
    @if ($chooses)
        @if ($todayChoice)
            {{ $label($todayChoice->currency) }} <span class="text-sm text-bend-soft">since @date($todayChoice->effective_from)</span>
        @else
            <span class="text-bend-soft">Work hours currency not recorded</span>
        @endif
        @if ($altCurrencyName === null)
            <span class="block text-sm text-bend-soft">The alternative currency has no name yet: set the policy setting wh.alt_currency_name.</span>
        @endif
    @else
        <span class="text-bend-soft">Only the history from when they received the invoices</span>
    @endif
    @if ($choices->isNotEmpty())
        <details class="mt-1 text-sm">
            <summary class="cursor-pointer text-bend-teal">Currency history</summary>
            <ul class="mt-1 flex flex-col gap-1">
                @foreach ($choices as $choice)
                    <li class="flex flex-wrap items-center gap-2">
                        <span>{{ $label($choice->currency) }} from @date($choice->effective_from)@if ($choice->notes) ({{ $choice->notes }})@endif</span>
                        @can('edit-register')
                            @include('register::partials.withdraw', ['action' => route('wh.currency-choices.withdraw', $choice->id, false), 'what' => 'the currency choice from '.\Modules\Core\Pages\Format::date($choice->effective_from)])
                        @endcan
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
    @if ($chooses)
        @can('edit-register')
            <x-slot:actions>
                <x-dialog :id="$dialog" title="Record a currency choice" trigger="Record">
                    <form method="POST" action="{{ route('wh.currency.store', $owner->id, false) }}" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="{{ $dialog }}">
                        <x-field label="Pays work hours in" type="select" name="currency" required :error="null">
                            <option value="dollars" @selected(old('currency') === 'dollars')>Dollars</option>
                            <option value="alternative" @selected(old('currency') === 'alternative')>{{ $altCurrencyName ?? 'The alternative currency' }}</option>
                        </x-field>
                        <x-field label="From" type="date" name="effective_from" required :min="$owner->owned_from->toDateString()" :value="old('dialog') === $dialog ? old('effective_from') : null" :error="null" :old="false" />
                        <x-field label="Notes (optional)" name="notes" personal-note maxlength="500" :value="old('dialog') === $dialog ? old('notes') : null" full :error="null" :old="false" />
                        <x-form-actions>
                            <x-button size="sm">Record</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </x-form-actions>
                    </form>
                </x-dialog>
            </x-slot:actions>
        @endcan
    @endif
</x-fact>
@endif
