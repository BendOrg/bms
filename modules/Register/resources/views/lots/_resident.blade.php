{{-- One person's stay in a household, as a folded card: name, role and where things stand show; a click rolls
     down the details and what can be done. Needs $occupancy and the lot page's variables. --}}
@php
    $past = $occupancy->moved_out !== null && $occupancy->moved_out->toDateString() <= $today;
    $upcoming = ! $past && $occupancy->moved_in->toDateString() > $today;
    $role = \Modules\Register\Models\Occupancy::ROLES[$occupancy->role];
    $officerMore = Gate::allows('edit-register');
    $ownerMore = $ownerControls && in_array($occupancy->id, $ownerActsOn, true);
@endphp
<x-fold-card id="stay-{{ $occupancy->id }}" :muted="$past" :data-past="$past ? 'true' : null">
    <x-slot:summary>
        <span class="font-semibold text-bend-ink">{{ $occupancy->contact->name }}</span>
        <span class="text-sm text-bend-soft">{{ $role }}</span>
        @if ($past)
            <span class="text-sm text-bend-soft">moved out {{ $occupancy->moved_out->format('j M Y') }}</span>
        @elseif ($upcoming)
            <x-badge kind="warn">moves in {{ $occupancy->moved_in->format('j M Y') }}</x-badge>
        @elseif ($occupancy->expected_until)
            <x-badge kind="warn">until about {{ $occupancy->expected_until->format('j M Y') }}</x-badge>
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
                <a href="/contacts/{{ $occupancy->contact_id }}" class="text-bend-teal underline">{{ $occupancy->contact->name }}</a>
            @else
                {{ $occupancy->contact->name }}
            @endcan
        </x-fact>
        <x-fact label="Lives here as">
            {{ $role }}
            @if (! $past && isset($roleHelp[$occupancy->role]))
                <span class="ml-0.5 inline-flex size-5 cursor-help items-center justify-center rounded-full bg-bend-teal-light text-xs font-semibold italic text-bend-teal-dark" tabindex="0" role="img" title="{{ $roleHelp[$occupancy->role] }}" aria-label="{{ $roleHelp[$occupancy->role] }}">i</span>
                @if ($owing !== null && ! in_array($occupancy->role, $owing, true))
                    <span class="text-sm text-bend-soft">(no work hours)</span>
                @endif
            @endif
        </x-fact>
        <x-fact label="Moved in">{{ $occupancy->moved_in->format('j M Y') }}</x-fact>
        <x-fact label="Moved out">
            @if ($past)
                {{ $occupancy->moved_out->format('j M Y') }}
            @elseif ($occupancy->expected_until)
                <span class="text-bend-soft">Expected about {{ $occupancy->expected_until->format('j M Y') }}</span>
            @else
                <span class="text-bend-soft">Still living here</span>
            @endif
            @if (! $past && $occupancy->moved_out === null)
                @if ($officerMore)
                    <x-slot:actions>
                        <a href="/register/occupancies/{{ $occupancy->id }}/move-out" class="text-sm text-bend-teal underline hover:text-bend-teal-dark">Moving out</a>
                    </x-slot:actions>
                @elseif ($ownerMore && ! $upcoming)
                    <x-slot:actions>
                        <a href="/my-lots/{{ $lot->id }}/stays/{{ $occupancy->id }}/move-out" class="text-sm text-bend-teal underline hover:text-bend-teal-dark">Move out</a>
                    </x-slot:actions>
                @elseif (! $upcoming && Gate::allows('move-out-self', $occupancy))
                    <x-slot:actions>
                        <a href="/me/homes/{{ $occupancy->id }}/move-out" class="text-sm text-bend-teal underline hover:text-bend-teal-dark">Move out</a>
                    </x-slot:actions>
                @endif
            @endif
        </x-fact>
        @if ($occupancy->isCurrentHome())
            <x-fact label="Household bills">
                @if ($occupancy->receives_bills)
                    Receives the household bills
                @else
                    <span class="text-bend-soft">Someone else receives them</span>
                    @can('edit-register')
                        <x-slot:actions>
                            <form method="POST" action="/register/occupancies/{{ $occupancy->id }}/receives-bills">
                                @csrf
                                <button class="text-sm text-bend-teal underline hover:text-bend-teal-dark">Send the bills here</button>
                            </form>
                        </x-slot:actions>
                    @endcan
                @endif
            </x-fact>
        @endif
    </dl>

    @if ($officerMore || ($ownerMore && in_array($occupancy->id, $ownerWithdrawable, true)))
        <p class="mt-2 border-t border-bend-line pt-2 text-sm text-bend-soft print:hidden">
            More:
            @if ($officerMore)
                @include('register::partials.withdraw', ['action' => "/register/occupancies/{$occupancy->id}/withdraw", 'what' => 'this entry for '.$occupancy->contact->name])
            @else
                @include('register::partials.withdraw', ['action' => "/my-lots/{$lot->id}/stays/{$occupancy->id}/withdraw", 'what' => 'this entry for '.$occupancy->contact->name])
            @endif
        </p>
    @endif
</x-fold-card>
