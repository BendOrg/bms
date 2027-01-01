{{-- Slot register.lot.owner: the currency the owner who receives the invoices pays their work-hour bill in, dated
     like a signed policy, as one line of the owner's fact sheet. Other owners only show the history they kept from
     when they received the invoices, so a mistake can be withdrawn. Every owner, past ones too: an earlier period's
     bill may still go to them. --}}
@php($dialog = "currency-{$owner->id}")
@if ($chooses || $choices->isNotEmpty())
<x-fact label="Work hours paid in">
    @if ($chooses)
        @if ($todayChoice)
            {{ $labels[$todayChoice->id] }} <x-help as="span">since @date($todayChoice->effective_from)</x-help>
        @else
            <span class="text-muted">Work hours currency not recorded</span>
        @endif
        @if ($altCurrencyName === null)
            <x-help as="span" class="block">The alternative currency has no name yet: set the policy setting wh.alt_currency_name.</x-help>
        @endif
    @else
        <span class="text-muted">Only the history from when they received the invoices</span>
    @endif
    @if ($choices->isNotEmpty())
        <details class="mt-1 text-sm">
            <summary class="cursor-pointer text-link">Currency history</summary>
            <ul class="mt-1 flex flex-col gap-1">
                @foreach ($choices as $choice)
                    <li class="flex flex-wrap items-center gap-2">
                        <span>{{ $labels[$choice->id] }} from @date($choice->effective_from)@if ($choice->notes && $seesNotes) ({{ $choice->notes }})@endif</span>
                        @can('edit-register')
                            @include('register::partials.withdraw', ['action' => route('wh.currency-choices.withdraw', $choice->id, false), 'what' => $withdrawWhat[$choice->id]])
                        @endcan
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
    @if ($ownChoice)
        <x-slot:actions>
            <x-dialog :id="$dialog" title="Pay work hours in" :trigger="$choices->isEmpty() ? 'Choose' : 'Change'" button>
                <form method="POST" action="{{ route('wh.my-currency.choose', $owner->id, false) }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="dialog" value="{{ $dialog }}">
                    <x-help>This is for hours your lot owes and nobody worked. It counts for every bill that has not been made yet, and you can change it again.</x-help>
                    <x-field label="I pay in" type="select" name="currency" required :returned="old('dialog') === $dialog">
                        <option value="dollars">Dollars</option>
                        <option value="alternative" @selected($todayChoice?->currency === 'alternative')>{{ $altCurrencyName ?? 'The alternative currency' }}</option>
                    </x-field>
                    <x-form-actions>
                        <x-button size="sm">Save</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
        </x-slot:actions>
    @elseif ($chooses)
        @can('edit-register')
            <x-slot:actions>
                <x-dialog :id="$dialog" title="Record a currency choice" trigger="Record" button>
                    <form method="POST" action="{{ route('wh.currency.store', $owner->id, false) }}" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="{{ $dialog }}">
                        <x-field label="Pays work hours in" type="select" name="currency" required :returned="old('dialog') === $dialog">
                            <option value="dollars" @selected(old('currency') === 'dollars')>Dollars</option>
                            <option value="alternative" @selected(old('currency') === 'alternative')>{{ $altCurrencyName ?? 'The alternative currency' }}</option>
                        </x-field>
                        <x-field label="From" type="date" name="effective_from" required :min="$owner->from->toDateString()" :returned="old('dialog') === $dialog" />
                        <x-field label="Notes (optional)" name="notes" personal-note maxlength="500" full :returned="old('dialog') === $dialog" />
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
