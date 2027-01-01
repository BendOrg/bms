{{-- Slot register.contact: what an organisation pays for its lots' work hours, from when (#412, #451), newest change first. Shown to
     whoever sees the hours periods; only manage-wh-org-deals adds or withdraws a row. --}}
<x-collapsible-section tone="orange" id="wh-deal">
<x-slot:heading>Work hours deal</x-slot:heading>
<x-card tone="orange">
    <p>
        @if ($inForce)
            {{ ucfirst($inForce->arrangement()->does()) }}, since @date($inForce->from_date)
        @else
            {{ ucfirst($none->does()) }}
        @endif
    </p>
    <x-help class="mt-1">An organisation pays for the hours its residents did not work, like any lot owner, until something else is recorded here. With the deal it pays as the Work Contributions Policy says for organisations, and the hours one of its households did over make up for its other households that fell short. An exempt organisation gets no bill for work hours.</x-help>
    @if ($mayManage)
        <div class="mt-3 flex flex-wrap gap-2">
            <x-dialog id="add-org-deal" title="Change what it pays for work hours" trigger="Add a change" button>
                <form method="POST" action="{{ route('wh.org-deals.store', [], false) }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="dialog" value="add-org-deal">
                    <input type="hidden" name="contact_id" value="{{ $organisation->id }}">
                    <x-field label="From" type="date" name="from_date" required full help="A change applies from the first period that starts on or after this date." :returned="old('dialog') === 'add-org-deal'" />
                    <x-field label="What it pays from then" type="select" name="arrangement" required full :returned="old('dialog') === 'add-org-deal'">
                        @foreach ($arrangements as $arrangement)
                            <option value="{{ $arrangement->value }}" @selected(old('dialog') === 'add-org-deal' && old('arrangement') === $arrangement->value)>{{ $arrangement->label() }}</option>
                        @endforeach
                    </x-field>
                    <x-field label="Decision" name="decision_ref" required maxlength="80" full :returned="old('dialog') === 'add-org-deal'" />
                    <x-field label="Notes (optional)" name="notes" personal-note maxlength="500" full :returned="old('dialog') === 'add-org-deal'" />
                    <x-form-actions>
                        <x-button size="sm">Add the change</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
        </div>
    @endif
    @if ($deals->isNotEmpty())
        <ul class="mt-3 flex flex-col gap-2">
            @foreach ($deals as $deal)
                <li class="flex flex-wrap items-center gap-2">
                    <span>@date($deal->from_date): {{ $deal->arrangement()->does() }}, {{ $deal->decision_ref }}@if ($deal->notes) ({{ $deal->notes }})@endif</span>
                    @if ($mayManage)
                        <x-dialog id="withdraw-org-deal-{{ $deal->id }}" title="Withdraw the change from {{ $deal->from_date->format('j M Y') }}" trigger="Withdraw" button>
                            <form method="POST" action="{{ route('wh.org-deals.withdraw', $deal->id, false) }}" class="flex flex-col gap-3">
                                @csrf
                                <input type="hidden" name="dialog" value="withdraw-org-deal-{{ $deal->id }}">
                                <x-field name="reason" personal-note required maxlength="255" label="Reason" full :returned="old('dialog') === 'withdraw-org-deal-'.$deal->id" />
                                <x-form-actions>
                                    <x-button variant="danger" size="sm">Withdraw</x-button>
                                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                </x-form-actions>
                            </form>
                        </x-dialog>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</x-card>
</x-collapsible-section>
