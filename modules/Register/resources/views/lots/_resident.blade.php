{{-- One person's stay in a household, as a folded card: name, role and where things stand show; a click rolls
     down the details and what can be done. Needs $occupancy and the lot page's variables. --}}
@php
    $past = $occupancy->hasMovedOutBy($today);
    $upcoming = ! $past && $occupancy->movesInAfter($today);
    $role = $occupancy->roleLabel();
    $officerMore = $officer;
    $ownerMore = $ownerControls && in_array($occupancy->id, $ownerActsOn, true);
@endphp
<x-fold-card id="stay-{{ $occupancy->id }}" :muted="$past" :data-past="$past ? 'true' : null">
    <x-slot:summary>
        <span class="font-semibold text-body">{{ $occupancy->contact->name }}</span>
        <x-help as="span">{{ $role }}</x-help>
        @if ($past)
            <x-help as="span">moved out @date($occupancy->moved_out)</x-help>
        @elseif ($upcoming)
            <x-badge kind="warn">moves in @date($occupancy->moved_in)</x-badge>
        @elseif ($occupancy->isStay() && $occupancy->expected_until !== null && $occupancy->expected_until->toDateString() < $today)
            <x-badge kind="warn">was to end @date($occupancy->expected_until)</x-badge>
        @elseif ($occupancy->expected_until)
            <x-badge kind="warn">until about @date($occupancy->expected_until)</x-badge>
        @else
            <x-badge kind="signed">living here</x-badge>
        @endif
        @if ($occupancy->receives_bills && $occupancy->isCurrentHome())
            <x-badge kind="signed">receives household bills</x-badge>
        @endif
        @if (in_array($occupancy->contact_id, $lookedAfter, true))<x-badge>looked after</x-badge>@endif
        @if (in_array($occupancy->id, $ownerConfirms, true) || in_array($occupancy->id, $officerConfirms, true))<x-badge kind="warn">to confirm</x-badge>@endif
    </x-slot:summary>

    @if (in_array($occupancy->id, $ownerConfirms, true))
        <div class="mb-3 flex flex-wrap items-center gap-3 print:hidden">
            <p>{{ $occupancy->contact->name }} recorded this stay. Confirm it if it is right, or withdraw it below.</p>
            <form method="POST" action="{{ route('register.my-lots.stays.confirm', ['lot' => $lot->id, 'occupancy' => $occupancy->id], false) }}">
                @csrf
                <x-button size="sm">Confirm the stay</x-button>
            </form>
        </div>
    @elseif (in_array($occupancy->id, $officerConfirms, true))
        <p class="mb-3 print:hidden">{{ $occupancy->contact->name }} recorded this stay. Confirm it under <a href="{{ route('register.owner-changes.index', [], false) }}">Changes by owners and residents</a>, or withdraw it below.</p>
    @endif

    <dl class="divide-y divide-divider">
        <x-fact label="Person">
            @can('see-person', $occupancy->contact)
                <a href="{{ route('register.contacts.show', $occupancy->contact_id, false) }}">{{ $occupancy->contact->name }}</a>
            @else
                {{ $occupancy->contact->name }}
            @endcan
        </x-fact>
        <x-fact label="Lives here as">
            {{ $role }}
            @pageSlot('register.lot.resident.role', ['occupancy' => $stayRecords[$occupancy->id], 'past' => $past])
        </x-fact>
        <x-fact label="Moved in">@date($occupancy->moved_in)</x-fact>
        <x-fact label="Moved out">
            @if ($past)
                @date($occupancy->moved_out)
            @elseif ($occupancy->expected_until)
                <span class="text-muted">Expected about @date($occupancy->expected_until)</span>
            @else
                <span class="text-muted">Still living here</span>
            @endif
            @if (! $past && $occupancy->moved_out === null)
                @if ($officerMore)
                    <x-slot:actions>
                        <x-button variant="secondary" size="sm" :href="route('register.occupancies.move-out', $occupancy->id, false)">Moving out</x-button>
                    </x-slot:actions>
                @elseif ($ownerMore && ! $upcoming)
                    <x-slot:actions>
                        <x-button variant="secondary" size="sm" :href="route('register.my-lots.stays.move-out', ['lot' => $lot->id, 'occupancy' => $occupancy->id], false)">Move out</x-button>
                    </x-slot:actions>
                @elseif (! $upcoming)
                    @can('move-out-self', $occupancy)
                        <x-slot:actions>
                            <x-button variant="secondary" size="sm" :href="route('register.me.move-out', $occupancy->id, false)">Move out</x-button>
                        </x-slot:actions>
                    @endcan
                @endif
            @endif
        </x-fact>
        @if (! $past && $occupancy->moved_out === null && $occupancy->isStay() && ($officerMore || $ownerMore))
            {{-- A stay that runs longer than planned keeps counting once its expected end moves (#325). --}}
            <x-fact label="Expected end">
                @if ($occupancy->expected_until)
                    @date($occupancy->expected_until)
                @else
                    <span class="text-muted">None given</span>
                @endif
                <x-slot:actions>
                    {{-- One per stay, so it sits in a pop-up (#385); a refused date opens it again. --}}
                    <x-dialog id="expected-end-{{ $occupancy->id }}" title="Expected end of {{ $occupancy->contact->name }}’s stay" trigger="Change the expected end" button>
                        <form method="POST" class="flex flex-col gap-3"
                              action="{{ $officerMore ? route('register.occupancies.expected-until', $occupancy->id, false) : route('register.my-lots.stays.expected-until', ['lot' => $lot->id, 'occupancy' => $occupancy->id], false) }}">
                            @csrf
                            <input type="hidden" name="dialog" value="expected-end-{{ $occupancy->id }}">
                            <x-field label="Expected end" type="date" name="expected_until" required :value="$occupancy->expected_until?->toDateString()"
                                     min="{{ $officerMore ? $occupancy->moved_in->toDateString() : max($today, $occupancy->moved_in->toDateString()) }}"
                                     full :returned="old('dialog') === 'expected-end-'.$occupancy->id" />
                            <x-form-actions>
                                <x-button size="sm">Save</x-button>
                                <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                            </x-form-actions>
                        </form>
                    </x-dialog>
                </x-slot:actions>
            </x-fact>
        @endif
        @if ($occupancy->isCurrentHome())
            <x-fact label="Household bills">
                @if ($occupancy->receives_bills)
                    Receives the household bills
                @else
                    <span class="text-muted">Someone else receives them</span>
                    @can('edit-register')
                        <x-slot:actions>
                            <form method="POST" action="{{ route('register.occupancies.receives-bills', $occupancy->id, false) }}">
                                @csrf
                                <x-link type="submit" class="text-sm">Send the bills here</x-link>
                            </form>
                        </x-slot:actions>
                    @endcan
                @endif
            </x-fact>
        @endif
    </dl>

    @if ($officerMore || ($ownerMore && in_array($occupancy->id, $ownerWithdrawable, true)))
        <x-help as="div" class="mt-2 border-t border-divider pt-2 print:hidden">
            More:
            @if ($officerMore)
                @include('register::partials.withdraw', ['action' => route('register.occupancies.withdraw', $occupancy->id, false), 'what' => 'this entry for '.$occupancy->contact->name])
            @else
                @include('register::partials.withdraw', ['action' => route('register.my-lots.stays.withdraw', ['lot' => $lot->id, 'occupancy' => $occupancy->id], false), 'what' => 'this entry for '.$occupancy->contact->name])
            @endif
        </x-help>
    @endif
</x-fold-card>
