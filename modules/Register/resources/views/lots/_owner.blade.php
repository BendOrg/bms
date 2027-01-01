{{-- One owner of the lot, as a folded card: the name and dates show; a click rolls down the fact sheet.
     Needs $owner and the lot page's variables. --}}
@php
    $past = ! $owner->hasNotEndedBy($today);
    // One definition of owning on a day (#182): a buyer entered ahead is not an owner yet, the seller still is.
    $current = $owner->isOwningOn($today);
    // BMS always ticks one owner; with several, somebody still says whether it is the right one (#475).
    $confirmPayer = $owner->receives_invoice && $ownersNow > 1 && $owner->invoice_chosen_at === null;
    $seesOwnerAgent = $history || $ownerControls;
    $changesThisAgent = in_array($owner->id, $agentChangeable, true);
@endphp
<x-fold-card id="owner-{{ $owner->id }}" :muted="$past" :data-past="$past ? 'true' : null">
    <x-slot:summary>
        <span class="font-semibold text-body">{{ $owner->contact->name }}</span>
        <x-help as="span">@date($owner->owned_from) – @date($owner->owned_to, 'now')</x-help>
        @if ($current && $owner->receives_invoice)
            <x-badge kind="signed">receives invoices</x-badge>
        @endif
    </x-slot:summary>

    <dl class="divide-y divide-divider">
        <x-fact label="Owner">
            @can('see-person', $owner->contact)
                <a href="{{ route('register.contacts.show', $owner->contact_id, false) }}">{{ $owner->contact->name }}</a>
            @else
                {{ $owner->contact->name }}
            @endcan
        </x-fact>

        <x-fact label="Owned">
            @date($owner->owned_from) – @date($owner->owned_to, 'now')
            @if ($current)
                @can('edit-register')
                    <x-slot:actions>
                        <x-dialog id="owner-end-{{ $owner->id }}" title="Ownership ended" button>
                            <form method="POST" action="{{ route('register.lot-owners.end', $owner->id, false) }}" class="flex flex-col gap-3">
                                @csrf
                                <input type="hidden" name="dialog" value="owner-end-{{ $owner->id }}">
                                <x-help>The last day {{ $owner->contact->name }} owned Lot {{ $lot->lot_no }}.</x-help>
                                <x-field label="Ownership ended on" type="date" name="owned_to" :value="$today" :min="$owner->owned_from->toDateString()" :max="$today" required :returned="old('dialog') === 'owner-end-'.$owner->id" />
                                <x-form-actions>
                                    <x-button size="sm">Ownership ended</x-button>
                                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                </x-form-actions>
                            </form>
                        </x-dialog>
                    </x-slot:actions>
                @endcan
            @endif
        </x-fact>

        @if ($current)
            <x-fact label="Invoices">
                @if ($owner->receives_invoice)
                    Receives the lot's invoices
                    @if ($confirmPayer && $choosesPayer)<x-help as="span" class="block">Is that right? If another owner pays, press "Send the invoices here" on theirs.</x-help>@endif
                @else
                    <span class="text-muted">Another owner receives them</span>
                @endif
                @if ($choosesPayer && ($confirmPayer || ! $owner->receives_invoice))
                    <x-slot:actions>
                        <form method="POST" action="{{ route($ownerControls ? 'register.my-lots.lot-owners.receives-invoice' : 'register.lots.owners.receives-invoice', ['lot' => $lot->id, 'owner' => $owner->id], false) }}">
                            @csrf
                            <x-button variant="secondary" size="sm">{{ $confirmPayer ? "Yes, that's right" : 'Send the invoices here' }}</x-button>
                        </form>
                    </x-slot:actions>
                @endif
            </x-fact>
        @endif

        @if ($seesOwnerAgent && ($owner->agency || ($changesThisAgent && ! $past)))
            <x-fact label="Agent">
                @if ($owner->agency)
                    @include('register::partials.agency-link', ['agency' => $owner->agency])
                @else
                    <span class="text-muted">None</span>
                @endif
                @if (! $past && ($changesThisAgent || $owner->agency))
                    <x-slot:actions>
                        @if ($changesThisAgent)
                            @include('register::partials.agent-dialog', [
                                'id' => "owner-agent-{$owner->id}",
                                'title' => $owner->agency ? 'Change the agent' : 'Add an agent',
                                'trigger' => $owner->agency ? 'Change' : 'Add an agent',
                                'action' => $ownerControls ? route('register.my-lots.lot-owners.agent', ['lot' => $lot->id, 'owner' => $owner->id], false) : route('register.lot-owners.agent', $owner->id, false),
                                'current' => $owner->agency,
                            ])
                        @endif
                        @if ($owner->agency)
                            @include('register::lots._agency-edit', ['agency' => $owner->agency, 'id' => "agency-edit-owner-{$owner->id}"])
                        @endif
                    </x-slot:actions>
                @endif
            </x-fact>
        @endif

        {{-- Other modules' facts about the ownership (Work hours: the currency the bill is paid in). --}}
        @pageSlot('register.lot.owner', ['lot' => $lotRecord, 'owner' => $ownerRecords[$owner->id], 'today' => $today])
    </dl>

    @can('edit-register')
        <x-help as="div" class="mt-2 border-t border-divider pt-2 print:hidden">
            More: @include('register::partials.withdraw', ['action' => route('register.lot-owners.withdraw', $owner->id, false), 'what' => 'this ownership'])
        </x-help>
    @endcan
</x-fold-card>
