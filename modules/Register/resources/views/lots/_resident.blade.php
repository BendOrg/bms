{{-- One person's stay in a household, as a folded card: name, role and where things stand show; a click rolls
     down the details and what can be done. Needs $occupancy and the lot page's variables. --}}
@php
    $past = $occupancy->moved_out !== null && $occupancy->moved_out->toDateString() <= $today;
    $upcoming = ! $past && $occupancy->moved_in->toDateString() > $today;
    $role = $occupancy->roleLabel();
    $officerMore = $officer;
    $ownerMore = $ownerControls && in_array($occupancy->id, $ownerActsOn, true);
@endphp
<x-fold-card id="stay-{{ $occupancy->id }}" :muted="$past" :data-past="$past ? 'true' : null">
    <x-slot:summary>
        <span class="font-semibold text-bend-ink">{{ $occupancy->contact->name }}</span>
        <span class="text-sm text-bend-soft">{{ $role }}</span>
        @if ($past)
            <span class="text-sm text-bend-soft">moved out @date($occupancy->moved_out)</span>
        @elseif ($upcoming)
            <x-badge kind="warn">moves in @date($occupancy->moved_in)</x-badge>
        @elseif ($occupancy->expected_until)
            <x-badge kind="warn">until about @date($occupancy->expected_until)</x-badge>
        @else
            <x-badge kind="signed">living here</x-badge>
        @endif
        @if ($occupancy->receives_bills && $occupancy->isCurrentHome())
            <x-badge kind="signed">receives household bills</x-badge>
        @endif
        @if (in_array($occupancy->contact_id, $lookedAfter, true))<x-badge>looked after</x-badge>@endif
    </x-slot:summary>

    <dl class="divide-y divide-bend-line">
        <x-fact label="Person">
            @can('see-person', $occupancy->contact)
                <a href="{{ route('register.contacts.show', $occupancy->contact_id, false) }}">{{ $occupancy->contact->name }}</a>
            @else
                {{ $occupancy->contact->name }}
            @endcan
        </x-fact>
        <x-fact label="Lives here as">
            {{ $role }}
            @pageSlot('register.lot.resident.role', ['occupancy' => \Modules\Register\Api\RegisterReader::stayOf($occupancy), 'past' => $past])
        </x-fact>
        <x-fact label="Moved in">@date($occupancy->moved_in)</x-fact>
        <x-fact label="Moved out">
            @if ($past)
                @date($occupancy->moved_out)
            @elseif ($occupancy->expected_until)
                <span class="text-bend-soft">Expected about @date($occupancy->expected_until)</span>
            @else
                <span class="text-bend-soft">Still living here</span>
            @endif
            @if (! $past && $occupancy->moved_out === null)
                @if ($officerMore)
                    <x-slot:actions>
                        <a href="{{ route('register.occupancies.move-out', $occupancy->id, false) }}" class="text-sm">Moving out</a>
                    </x-slot:actions>
                @elseif ($ownerMore && ! $upcoming)
                    <x-slot:actions>
                        <a href="{{ route('register.my-lots.stays.move-out', ['lot' => $lot->id, 'occupancy' => $occupancy->id], false) }}" class="text-sm">Move out</a>
                    </x-slot:actions>
                @elseif (! $upcoming && Gate::allows('move-out-self', $occupancy))
                    <x-slot:actions>
                        <a href="{{ route('register.me.move-out', $occupancy->id, false) }}" class="text-sm">Move out</a>
                    </x-slot:actions>
                @endif
            @endif
        </x-fact>
        @if (! $past && $occupancy->moved_out === null && $occupancy->isStay() && ($officerMore || $ownerMore))
            {{-- A stay that runs longer than planned keeps counting once its expected end moves (#325). --}}
            <x-fact label="Expected end">
                @if ($occupancy->expected_until)
                    @date($occupancy->expected_until)
                @else
                    <span class="text-bend-soft">None given</span>
                @endif
                <x-slot:actions>
                    <details data-print-closed class="inline-block text-left text-sm print:hidden">
                        <summary class="cursor-pointer underline">Change the expected end</summary>
                        <form method="POST" class="mt-1 flex flex-wrap items-end gap-1"
                              action="{{ $officerMore ? route('register.occupancies.expected-until', $occupancy->id, false) : route('register.my-lots.stays.expected-until', ['lot' => $lot->id, 'occupancy' => $occupancy->id], false) }}">
                            @csrf
                            {{-- :error="null": Several forms on this page send this field, one for each row: a refused one's error shows at the top of the page, not in every row (#215). --}}
                            <x-field label="Expected end" type="date" name="expected_until" required :value="$occupancy->expected_until?->toDateString()"
                                     min="{{ $officerMore ? $occupancy->moved_in->toDateString() : max($today, $occupancy->moved_in->toDateString()) }}"
                                     aria-label="Expected end of the stay of {{ $occupancy->contact->name }}" :error="null" :old="false" />
                            <x-button size="sm" variant="secondary">Save</x-button>
                        </form>
                    </details>
                </x-slot:actions>
            </x-fact>
        @endif
        @if ($occupancy->isCurrentHome())
            <x-fact label="Household bills">
                @if ($occupancy->receives_bills)
                    Receives the household bills
                @else
                    <span class="text-bend-soft">Someone else receives them</span>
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
        <div class="mt-2 border-t border-bend-line pt-2 text-sm text-bend-soft print:hidden">
            More:
            @if ($officerMore)
                @include('register::partials.withdraw', ['action' => route('register.occupancies.withdraw', $occupancy->id, false), 'what' => 'this entry for '.$occupancy->contact->name])
            @else
                @include('register::partials.withdraw', ['action' => route('register.my-lots.stays.withdraw', ['lot' => $lot->id, 'occupancy' => $occupancy->id], false), 'what' => 'this entry for '.$occupancy->contact->name])
            @endif
        </div>
    @endif
</x-fold-card>
