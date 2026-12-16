{{-- One owner of the lot, as a folded card: the name and dates show; a click rolls down the fact sheet.
     Needs $owner and the lot page's variables. --}}
@php
    $past = ! $owner->hasNotEndedBy($today);
    // One definition of owning on a day (#182): a buyer entered ahead is not an owner yet, the seller still is.
    $current = $owner->isOwningOn($today);
    $seesOwnerAgent = Gate::allows('view-register') || $ownerControls;
    // An owner sets the agent on their own ownership only, not a co-owner's (#184).
    $changesThisAgent = $changesAgents && (! $ownerControls || (int) $owner->contact_id === (int) auth()->id());
@endphp
<x-fold-card id="owner-{{ $owner->id }}" :muted="$past" :data-past="$past ? 'true' : null">
    <x-slot:summary>
        <span class="font-semibold text-bend-ink">{{ $owner->contact->name }}</span>
        <span class="text-sm text-bend-soft">{{ $owner->owned_from->format('j M Y') }} – {{ $owner->owned_to ? $owner->owned_to->format('j M Y') : 'now' }}</span>
        @if ($current && $owner->receives_invoice)
            <x-badge kind="signed">receives invoices</x-badge>
        @endif
    </x-slot:summary>

    <dl class="divide-y divide-bend-line">
        <x-fact label="Owner">
            @can('see-person', $owner->contact)
                <a href="/contacts/{{ $owner->contact_id }}" class="text-bend-teal underline">{{ $owner->contact->name }}</a>
            @else
                {{ $owner->contact->name }}
            @endcan
        </x-fact>

        <x-fact label="Owned">
            {{ $owner->owned_from->format('j M Y') }} – {{ $owner->owned_to ? $owner->owned_to->format('j M Y') : 'now' }}
            @if ($current)
                @can('edit-register')
                    <x-slot:actions>
                        <x-dialog id="owner-end-{{ $owner->id }}" title="Ownership ended">
                            <form method="POST" action="/register/lot-owners/{{ $owner->id }}/end" class="flex flex-col gap-3">
                                @csrf
                                <input type="hidden" name="dialog" value="owner-end-{{ $owner->id }}">
                                <p class="text-sm text-bend-soft">The last day {{ $owner->contact->name }} owned Lot {{ $lot->lot_no }}.</p>
                                <x-input label="Ownership ended on" type="date" name="owned_to" :value="$today" :min="$owner->owned_from->toDateString()" :max="$today" required />
                                <div class="flex gap-2">
                                    <x-button size="sm">Ownership ended</x-button>
                                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                </div>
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
                @else
                    <span class="text-bend-soft">Another owner receives them</span>
                    @can('edit-register')
                        <x-slot:actions>
                            <form method="POST" action="/register/lots/{{ $lot->id }}/owners/{{ $owner->id }}/receives-invoice">
                                @csrf
                                <button class="text-sm text-bend-teal underline hover:text-bend-teal-dark">Send the invoices here</button>
                            </form>
                        </x-slot:actions>
                    @endcan
                @endif
            </x-fact>
        @endif

        @if ($seesOwnerAgent && ($owner->agency || ($changesThisAgent && ! $past)))
            <x-fact label="Agent">
                @if ($owner->agency)
                    @include('register::partials.agency-link', ['agency' => $owner->agency])
                @else
                    <span class="text-bend-soft">None</span>
                @endif
                @if (! $past && ($changesThisAgent || $owner->agency))
                    <x-slot:actions>
                        @if ($changesThisAgent)
                            @include('register::partials.agent-dialog', [
                                'id' => "owner-agent-{$owner->id}",
                                'title' => $owner->agency ? 'Change the agent' : 'Add an agent',
                                'trigger' => $owner->agency ? 'Change' : 'Add an agent',
                                'action' => $ownerControls ? "/my-lots/{$lot->id}/lot-owners/{$owner->id}/agent" : "/register/lot-owners/{$owner->id}/agent",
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

        {{-- Every owner, past ones too: an earlier period's bill may still go to them. --}}
        @module('workhours')
            @can('view-register')
                @include('register::partials.currency-choice', ['owner' => $owner, 'choices' => $currencyChoices[$owner->id] ?? collect()])
            @endcan
        @endmodule
    </dl>

    @can('edit-register')
        <p class="mt-2 border-t border-bend-line pt-2 text-sm text-bend-soft print:hidden">
            More: @include('register::partials.withdraw', ['action' => "/register/lot-owners/{$owner->id}/withdraw", 'what' => 'this ownership'])
        </p>
    @endcan
</x-fold-card>
