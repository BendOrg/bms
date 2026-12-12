@extends('layouts.app')
@section('title', 'Lot '.$lot->lot_no)
@section('content')
    @can('view-register')
        <p class="text-sm text-bend-soft"><a href="/register" class="text-bend-teal underline">Residents</a> › Lot {{ $lot->lot_no }}</p>
    @endcan
    <x-page-heading>Lot {{ $lot->lot_no }}</x-page-heading>

    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    <div class="flex flex-wrap gap-3">
        <x-tile label="Unit entitlement">{{ $lot->unit_entitlement }}</x-tile>
        <x-tile label="Registered households">{{ $lot->households_count }}</x-tile>
    </div>
    @if ($lot->notes)
        <p class="mt-3 text-sm text-bend-soft">{{ $lot->notes }}</p>
    @endif
    @can('edit-register')
        <p class="mt-3 flex flex-wrap gap-2">
            <a href="/register/lots/{{ $lot->id }}/edit" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-2 py-1 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Edit the lot</a>
            <a href="/register/lots/{{ $lot->id }}/owners" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-2 py-1 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Change the owner</a>
        </p>
    @endcan

    <p class="mt-7 mb-3 text-sm print:hidden"><button type="button" data-sections-toggle class="text-bend-teal underline">Open all</button></p>
    @php
        $ownersNow = $owners->filter(fn ($o) => $o->owned_to === null || $o->owned_to->toDateString() > $today)->count();
    @endphp
    <x-collapsible-section tone="orange" id="owners"
        :summary="$ownersNow === 0 ? 'no owner now' : $ownersNow.' '.Str::plural('owner', $ownersNow).' now'">
    <x-slot:heading>Owners</x-slot:heading>
    <x-card tone="orange">
    <x-table>
        <thead><tr><th>Owner</th><th>From</th><th>To</th><th></th></tr></thead>
        <tbody>
            @forelse ($owners as $owner)
                @php
                    $past = $owner->owned_to !== null && $owner->owned_to->toDateString() <= $today;
                @endphp
                <tr @class(['text-bend-soft' => $past]) @if ($past) data-past="true" @endif>
                    <td>
                        @can('see-person', $owner->contact)
                            <a href="/contacts/{{ $owner->contact_id }}" class="text-bend-teal underline">{{ $owner->contact->name }}</a>
                        @else
                            {{ $owner->contact->name }}
                        @endcan
                    </td>
                    <td>{{ $owner->owned_from->format('j M Y') }}</td>
                    <td>{{ $owner->owned_to ? $owner->owned_to->format('j M Y') : 'now' }}</td>
                    <td>
                        @if ($owner->owned_to === null)
                            @if ($owner->receives_invoice)
                                <x-badge kind="signed">receives invoices</x-badge>
                            @else
                                @can('edit-register')
                                    <form method="POST" action="/register/lots/{{ $lot->id }}/owners/{{ $owner->id }}/receives-invoice" class="mb-1">
                                        @csrf
                                        <x-button variant="secondary" size="sm">Send the invoices here</x-button>
                                    </form>
                                @endcan
                            @endif
                        @endif
                        {{-- Every owner, past ones too: an earlier period's bill may still go to them. --}}
                        @module('workhours')
                            @can('view-register')
                                @include('register::partials.currency-choice', ['owner' => $owner, 'choices' => $currencyChoices[$owner->id] ?? collect()])
                            @endcan
                        @endmodule
                        @can('edit-register')
                            @if ($owner->owned_to === null)
                                <form method="POST" action="/register/lot-owners/{{ $owner->id }}/end" class="flex flex-wrap items-center gap-1">
                                    @csrf
                                    <input type="date" name="owned_to" value="{{ $today }}" min="{{ $owner->owned_from->toDateString() }}" max="{{ $today }}" required aria-label="Ownership ended on" class="rounded-lg border border-bend-line bg-white px-2 py-1 text-sm">
                                    <x-button variant="secondary" size="sm">Ownership ended</x-button>
                                </form>
                            @endif
                            @include('register::partials.withdraw', ['action' => "/register/lot-owners/{$owner->id}/withdraw", 'what' => 'this ownership'])
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-bend-soft">No owner on record.</td></tr>
            @endforelse
        </tbody>
    </x-table>
    </x-card>
    </x-collapsible-section>

    @foreach ($households as $household)
        @php
            // The agreement in force is the latest one signed by whoever receives the bills now.
            $payer = $household->occupancies->first(fn ($o) => $o->receives_bills && $o->isCurrentHome());
            $agreement = $payer === null ? null : $household->electricityAgreements
                ->where('contact_id', $payer->contact_id)->sortByDesc(fn ($a) => [$a->signed_on->toDateString(), $a->id])->first();
            $occupancies = $household->occupancies
                ->sortBy(fn ($o) => [$o->moved_out !== null && $o->moved_out->toDateString() <= $today ? 1 : 0, $o->moved_in->toDateString(), $o->id])
                ->values();
            $livingNow = $occupancies->filter(fn ($o) => $o->moved_in->toDateString() <= $today
                && ($o->moved_out === null || $o->moved_out->toDateString() > $today))->count();
            $tone = ['teal', 'leaf'][$loop->index % 2];
        @endphp
        <x-collapsible-section :tone="$tone" id="household-{{ $household->id }}"
            :summary="$livingNow === 0 ? 'nobody living here' : $livingNow.' living here'">
        <x-slot:heading>Household {{ $household->label }}</x-slot:heading>
        <x-card :tone="$tone">
        <p class="mb-2 flex flex-wrap items-center gap-2">
            @if ($household->pays_electricity)<x-badge>pays electricity</x-badge>@endif
            @module('workhours')
                @if ($household->does_work_hours)<x-badge>does work hours</x-badge>@endif
            @endmodule
            @if ($agreement)
                <x-badge kind="signed">Electricity Agreement v{{ $agreement->version }}, signed by {{ $payer->contact->name }} {{ $agreement->signed_on->format('j M Y') }}</x-badge>
            @elseif ($payer)
                <x-badge kind="warn">no Electricity Agreement signed by {{ $payer->contact->name }}</x-badge>
            @else
                <x-badge kind="warn">no Electricity Agreement: nobody receives the bills</x-badge>
            @endif
            @can('edit-register')
                <a href="/register/households/{{ $household->id }}/edit" class="text-sm text-bend-teal underline">Edit the household</a>
            @endcan
        </p>

        <x-table>
            <thead><tr><th>Name</th><th>As</th><th>Moved in</th><th>Moved out</th><th></th></tr></thead>
            <tbody>
                @forelse ($occupancies as $occupancy)
                    @php
                        $past = $occupancy->moved_out !== null && $occupancy->moved_out->toDateString() <= $today;
                        $upcoming = ! $past && $occupancy->moved_in->toDateString() > $today;
                    @endphp
                    <tr @class(['text-bend-soft' => $past]) @if ($past) data-past="true" @endif>
                        <td>
                            @can('see-person', $occupancy->contact)
                                <a href="/contacts/{{ $occupancy->contact_id }}" class="text-bend-teal underline">{{ $occupancy->contact->name }}</a>
                            @else
                                {{ $occupancy->contact->name }}
                            @endcan
                            @if (in_array($occupancy->contact_id, $lookedAfter, true))<x-badge>looked after</x-badge>@endif
                        </td>
                        <td>
                            {{ \Modules\Register\Models\Occupancy::ROLES[$occupancy->role] }}
                            @if (! $past && isset($roleHelp[$occupancy->role]))
                                <span class="ml-0.5 inline-flex size-5 cursor-help items-center justify-center rounded-full bg-bend-teal-light text-xs font-semibold italic text-bend-teal-dark" tabindex="0" role="img" title="{{ $roleHelp[$occupancy->role] }}" aria-label="{{ $roleHelp[$occupancy->role] }}">i</span>
                                @if ($owing !== null && ! in_array($occupancy->role, $owing, true))
                                    <br><span class="text-sm text-bend-soft">no work hours</span>
                                @endif
                            @endif
                        </td>
                        <td>{{ $occupancy->moved_in->format('j M Y') }}</td>
                        <td>
                            @if ($past)
                                {{ $occupancy->moved_out->format('j M Y') }}
                            @elseif ($upcoming)
                                <x-badge kind="warn">moves in {{ $occupancy->moved_in->format('j M Y') }}</x-badge>
                            @elseif ($occupancy->expected_until)
                                <x-badge kind="warn">until about {{ $occupancy->expected_until->format('j M Y') }}</x-badge>
                            @else
                                <x-badge kind="signed">living here</x-badge>
                            @endif
                        </td>
                        <td class="text-right">
                            @if ($occupancy->receives_bills && $occupancy->isCurrentHome())
                                <x-badge kind="signed">receives household bills</x-badge>
                            @elseif ($occupancy->isCurrentHome())
                                @can('edit-register')
                                    <form method="POST" action="/register/occupancies/{{ $occupancy->id }}/receives-bills" class="mb-1 inline">
                                        @csrf
                                        <x-button variant="secondary" size="sm">Send the bills here</x-button>
                                    </form>
                                @endcan
                            @endif
                            @can('edit-register')
                                @if (! $past && $occupancy->moved_out === null)
                                    <a href="/register/occupancies/{{ $occupancy->id }}/move-out" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-2 py-1 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Moving out</a>
                                @endif
                                @include('register::partials.withdraw', ['action' => "/register/occupancies/{$occupancy->id}/withdraw", 'what' => 'this entry for '.$occupancy->contact->name])
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-bend-soft">Nobody has lived here yet.</td></tr>
                @endforelse
            </tbody>
        </x-table>

        @can('edit-register')
            @if ($household->electricityAgreements->isNotEmpty())
                <ul class="mt-3 flex flex-col gap-1 text-sm">
                    @foreach ($household->electricityAgreements->sortByDesc('signed_on') as $recorded)
                        <li class="flex flex-wrap items-center gap-2">
                            <span>Electricity Agreement v{{ $recorded->version }}, {{ $recorded->signer ? 'signed by '.$recorded->signer->name : 'signer not recorded,' }} {{ $recorded->signed_on->format('j M Y') }}@if ($recorded->info_pack_given_on), info pack given {{ $recorded->info_pack_given_on->format('j M Y') }}@endif</span>
                            @include('register::partials.withdraw', ['action' => "/register/agreements/{$recorded->id}/withdraw", 'what' => 'Electricity Agreement v'.$recorded->version])
                        </li>
                    @endforeach
                </ul>
            @endif
            <div class="mt-3 flex flex-wrap items-start gap-3">
                <a href="/register/households/{{ $household->id }}/move-in" class="inline-flex items-center rounded-lg border border-transparent bg-bend-orange px-3 py-1.5 text-sm font-semibold text-white hover:bg-bend-orange-bright">Someone is moving in</a>
                <details class="rounded-lg border border-bend-line bg-white px-3 py-1.5 text-sm">
                    <summary class="cursor-pointer font-semibold text-bend-teal">Record an Electricity Agreement</summary>
                    <form method="POST" action="/register/households/{{ $household->id }}/agreements" class="mt-2 flex flex-wrap items-end gap-2">
                        @csrf
                        <p class="w-full text-sm text-bend-soft">{{ $payer ? 'Signed by '.$payer->contact->name.', who receives the household bills.' : 'Nobody here receives the household bills yet, so nobody can sign.' }}</p>
                        <x-input label="Version" name="version" required maxlength="20" />
                        <x-input label="Signed on" type="date" name="signed_on" required />
                        <x-input label="Info pack given on (optional)" type="date" name="info_pack_given_on" />
                        <x-button size="sm">Record</x-button>
                    </form>
                </details>
            </div>
        @endcan
        </x-card>
        </x-collapsible-section>
    @endforeach

    @can('edit-register')
        <x-collapsible-section tone="amber" id="add-household">
        <x-slot:heading>Add a household</x-slot:heading>
        <x-card tone="amber" class="max-w-2xl">
            <form method="POST" action="/register/lots/{{ $lot->id }}/households" class="flex flex-wrap items-end gap-3">
                @csrf
                <x-input label="Label (such as 4a)" name="label" required maxlength="60" />
                <input type="hidden" name="pays_electricity" value="0">
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="pays_electricity" value="1" checked> Pays electricity</label>
                @module('workhours')
                    <input type="hidden" name="does_work_hours" value="0">
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="does_work_hours" value="1" checked> Does work hours</label>
                @endmodule
                <x-button>Add</x-button>
            </form>
        </x-card>
        </x-collapsible-section>
    @endcan
@endsection
