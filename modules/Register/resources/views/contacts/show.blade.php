@extends('layouts.app')
@section('title', $contact->name)
@section('content')
    @can('view-contacts')
        <p class="text-sm text-bend-soft"><a href="/contacts" class="text-bend-teal underline">Contacts</a> › {{ $contact->name }}</p>
    @endcan
    <x-page-heading>{{ $contact->name }}</x-page-heading>
    @if ($contact->isOrganisation())
        <p class="mb-3"><x-badge>Organisation</x-badge> <span class="text-sm text-bend-soft">{{ $contact->first_name }} {{ $contact->last_name }} is the person we write to.</span></p>
    @endif

    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if (session('warning'))
        <x-flash warn>{{ session('warning') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    @if ($carers->isNotEmpty())
        <p class="mb-2 text-sm">Looked after by
            @foreach ($carers as $carer)
                @can('see-person', $carer)
                    <a href="/contacts/{{ $carer->id }}" class="text-bend-teal underline">{{ $carer->name }}</a>@else{{ $carer->name }}@endcan{{ $loop->last ? '.' : ',' }}
            @endforeach
        </p>
    @endif
    @if ($children->isNotEmpty())
        <p class="mb-2 text-sm">Looks after:
            @foreach ($children as $child)
                <a href="/contacts/{{ $child->id }}" class="text-bend-teal underline">{{ $child->name }}</a>@if (! $loop->last), @endif
            @endforeach
        </p>
    @endif

    @can('edit-register')
        <p class="flex flex-wrap gap-2">
            <a href="/contacts/{{ $contact->id }}/edit" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-2 py-1 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Edit details and groups</a>
        </p>
    @endcan

    <p class="mt-7 mb-3 text-sm print:hidden"><button type="button" data-sections-toggle class="text-bend-teal underline">Open all</button></p>
    <x-collapsible-section tone="leaf" id="details">
    <x-slot:heading>Details</x-slot:heading>
    <x-card tone="leaf">
    <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5">
        @if ($contact->isOrganisation())
            <dt class="text-bend-soft">Organisation name</dt><dd>{{ $contact->organisation_name }}</dd>
        @endif
        <dt class="text-bend-soft">First name</dt><dd>{{ $contact->first_name }}</dd>
        <dt class="text-bend-soft">Last name</dt><dd>{{ $contact->last_name }}</dd>
        @if ($showContacts)
            <dt class="text-bend-soft">Email</dt><dd>{{ $contact->email ?? 'none' }}</dd>
            <dt class="text-bend-soft">Phone</dt><dd>{{ $contact->phone ?? 'none' }}</dd>
            <dt class="text-bend-soft">Mobile</dt><dd>{{ $contact->mobile ?? 'none' }}</dd>
            @php
                // Where at Bend they live now (homes only, not visits), for an empty postal address.
                $bendHome = \Modules\Register\Models\Occupancy::bendHomesOf([$contact->id])->get($contact->id);
            @endphp
            <dt class="text-bend-soft">Postal address</dt><dd class="whitespace-pre-line">{{ $contact->address ?? ($bendHome ? 'none, lives at '.$bendHome.' at Bend' : 'none') }}</dd>
            <dt class="text-bend-soft">Address for service</dt><dd class="whitespace-pre-line">{{ $contact->address_for_service ?? ($contact->address ? 'none, the postal address is used' : 'none') }}</dd>
        @endif
        @if ($showStaff)
            <dt class="text-bend-soft">Notes for staff</dt><dd class="whitespace-pre-line">{{ $contact->notes ?? 'none' }}</dd>
        @endif
    </dl>
    @unless ($showContacts)
        <p class="mt-3 text-sm text-bend-soft">Contact details are shown only to the person and to those whose access groups let them see contacts.</p>
    @endunless
    </x-card>
    </x-collapsible-section>

    @php
        // An organisation is not a person: it lives nowhere, joins no group, has no carers and no log-in.
        // A card still shows when it already holds something, so nothing is left without a way to change it.
        $isPerson = ! $contact->isOrganisation();
    @endphp
    @if ($showStaff && ($isPerson || $contact->hasLogin()))
        <x-collapsible-section tone="orange" id="login">
        <x-slot:heading>Log-in</x-slot:heading>
        <x-card tone="orange">
        @include('register::contacts._login', ['contact' => $contact, 'error' => null])
        </x-card>
        </x-collapsible-section>
    @endif

    @if ($isPerson || $occupancies->isNotEmpty())
    <x-collapsible-section tone="orange" id="homes">
    <x-slot:heading>Where they live or lived</x-slot:heading>
    <x-card tone="orange">
    <x-table>
        <thead><tr><th>Household</th><th>As</th><th>Moved in</th><th>Moved out</th></tr></thead>
        <tbody>
            @forelse ($occupancies as $occupancy)
                @php
                    $lot = $occupancy->household->lot;
                    $past = $occupancy->moved_out !== null && $occupancy->moved_out->toDateString() <= $today;
                @endphp
                <tr @class(['text-bend-soft' => $past]) @if ($past) data-past="true" @endif>
                    <td>
                        @can('see-lot', $lot)
                            <a href="/register/lots/{{ $lot->id }}" class="text-bend-teal underline">Lot {{ $lot->lot_no }}, {{ $occupancy->household->label }}</a>
                        @else
                            Lot {{ $lot->lot_no }}, {{ $occupancy->household->label }}
                        @endcan
                    </td>
                    <td>{{ \Modules\Register\Models\Occupancy::ROLES[$occupancy->role] }}</td>
                    <td>{{ $occupancy->moved_in->format('j M Y') }}</td>
                    <td>{{ $past ? $occupancy->moved_out->format('j M Y') : 'living here' }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-bend-soft">Not living at Bend (owner or contact only).</td></tr>
            @endforelse
        </tbody>
    </x-table>
    </x-card>
    </x-collapsible-section>
    @endif

    @if ($owned->isNotEmpty())
        <x-collapsible-section tone="teal" id="owns">
        <x-slot:heading>Owns</x-slot:heading>
        <x-card tone="teal">
        <ul class="list-disc pl-5 text-sm">
            @foreach ($owned as $owner)
                <li>
                    @can('see-lot', $owner->lot)
                        <a href="/register/lots/{{ $owner->lot_id }}" class="text-bend-teal underline">Lot {{ $owner->lot->lot_no }}</a>@else Lot {{ $owner->lot->lot_no }}@endcan,
                    {{ $owner->owned_from->format('j M Y') }} to {{ $owner->owned_to ? $owner->owned_to->format('j M Y') : 'now' }}
                </li>
            @endforeach
        </ul>
        </x-card>
        </x-collapsible-section>
    @endif

    @if ($agentFor !== null && ($agentFor['owners']->isNotEmpty() || $agentFor['households']->isNotEmpty()))
        <x-collapsible-section tone="teal" id="agent-for">
        <x-slot:heading>Agent for</x-slot:heading>
        <x-card tone="teal">
        <ul class="list-disc pl-5 text-sm">
            @foreach ($agentFor['owners'] as $owner)
                <li>
                    @can('see-lot', $owner->lot)
                        <a href="/register/lots/{{ $owner->lot_id }}" class="text-bend-teal underline">Lot {{ $owner->lot->lot_no }}</a>@else Lot {{ $owner->lot->lot_no }}@endcan: agent of {{ $owner->contact->name }}
                </li>
            @endforeach
            @foreach ($agentFor['households'] as $record)
                <li>
                    @can('see-lot', $record->household->lot)
                        <a href="/register/lots/{{ $record->household->lot_id }}#household-{{ $record->household_id }}" class="text-bend-teal underline">{{ $record->household->label }}</a>@else {{ $record->household->label }}@endcan:
                    managing agent {{ $record->applies_from->toDateString() > $today ? 'from' : 'since' }} {{ $record->applies_from->format('j M Y') }}
                </li>
            @endforeach
        </ul>
        </x-card>
        </x-collapsible-section>
    @endif

    @if ($isPerson || $memberships->isNotEmpty())
    <x-collapsible-section tone="amber" id="groups">
    <x-slot:heading>Groups</x-slot:heading>
    <x-card tone="amber">
    @if ($memberships->isEmpty())
        <p class="text-sm text-bend-soft">None yet.</p>
    @else
        <p class="flex flex-wrap gap-2">
            @foreach ($memberships as $membership)
                <x-badge kind="signed">{{ $membership->group->label() }}@if ($membership->group_role === 'convenor') (convenor)@endif</x-badge>
            @endforeach
        </p>
    @endif
    </x-card>
    </x-collapsible-section>
    @endif

    @can('edit-register')
        @if ($isPerson || $carerLinks->isNotEmpty())
        <x-collapsible-section tone="teal" id="carers">
        <x-slot:heading>Carers and parents</x-slot:heading>
        <x-card tone="teal">
        @if ($carerLinks->isEmpty())
            <p class="text-sm text-bend-soft">Nobody looks after them.</p>
        @else
            <x-table>
                <thead><tr><th>Carer or parent</th><th>From</th><th>To</th><th></th></tr></thead>
                <tbody>
                    @foreach ($carerLinks as $link)
                        @php $past = $link->to !== null && $link->to->toDateString() <= $today; @endphp
                        <tr @class(['text-bend-soft' => $past]) @if ($past) data-past="true" @endif>
                            <td><a href="/contacts/{{ $link->carer_contact_id }}" class="text-bend-teal underline">{{ $link->carer->name }}</a></td>
                            <td>{{ $link->from->format('j M Y') }}</td>
                            <td>{{ $link->to ? $link->to->format('j M Y') : 'now' }}</td>
                            <td>
                                <div class="flex flex-wrap items-end gap-2">
                                    @if ($link->to === null)
                                        <form method="POST" action="/register/carer-links/{{ $link->id }}/end" class="flex items-center gap-1">
                                            @csrf
                                            <input type="date" name="to" value="{{ $today }}" min="{{ $link->from->toDateString() }}" required aria-label="First day no longer looking after them" class="rounded-lg border border-bend-line bg-white px-2 py-1 text-sm">
                                            <x-button variant="secondary">End</x-button>
                                        </form>
                                    @endif
                                    <form method="POST" action="/register/carer-links/{{ $link->id }}/withdraw" class="flex items-center gap-1">
                                        @csrf
                                        <x-input name="reason" required maxlength="200" placeholder="Reason" aria-label="Reason for withdrawing the link" />
                                        <x-button variant="danger">Withdraw</x-button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
        @if ($contact->isOrganisation())
            <p class="mt-2 text-sm text-bend-soft">An organisation has no carers and looks after nobody.</p>
        @else
            <div class="mt-4 max-w-2xl border-t border-bend-line pt-4">
                <form method="POST" action="/contacts/{{ $contact->id }}/carers" class="flex flex-wrap items-end gap-3">
                    @csrf
                    <x-input label="Carer or parent" type="select" name="carer_contact_id" required>
                        <option value="">Pick someone</option>
                        @foreach ($carerChoices as $choice)
                            <option value="{{ $choice->id }}" @selected((string) old('carer_contact_id') === (string) $choice->id)>{{ $choice->last_name }}, {{ $choice->first_name }}</option>
                        @endforeach
                    </x-input>
                    <x-input label="From" type="date" name="from" required :value="old('from', $today)" />
                    <x-button>Add a carer or parent</x-button>
                </form>
            </div>
        @endif
        </x-card>
        </x-collapsible-section>
        @endif

        @unless ($contact->is(auth()->user()))
            <x-collapsible-section tone="amber" id="withdraw">
            <x-slot:heading>Withdraw</x-slot:heading>
            <x-card tone="amber" class="max-w-2xl">
                <p class="mb-2 text-sm text-bend-soft">For a contact entered by mistake. Someone who lives or owns here now, or is due to move in or take over a lot, cannot be withdrawn: move them out or end the ownership first.</p>
                @if ($contact->hasLogin() && ! auth()->user()->isSystemAdmin())
                <p class="text-sm">{{ $contact->name }} has a log-in, which withdrawing ends, so a system admin withdraws them.</p>
                @else
                <form method="POST" action="/contacts/{{ $contact->id }}/withdraw" class="flex flex-wrap items-end gap-3">
                    @csrf
                    @method('PATCH')
                    <x-input label="Reason (the contact stays in the audit trail)" name="reason" required maxlength="200" />
                    <x-button variant="danger">Withdraw this contact</x-button>
                </form>
                @endif
            </x-card>
            </x-collapsible-section>
        @endunless
    @endcan
    @if ($removalPanel !== null && $isPerson)
        @include('core::removals._panel', ['person' => $contact, 'panel' => $removalPanel])
    @endif
@endsection
