@extends('layouts.app')
@section('title', $contact->name)
@section('content')
    @can('view-contacts')
        <x-breadcrumb :trail="[['Contacts', route('register.contacts.index', [], false)]]">{{ $contact->name }}</x-breadcrumb>
    @endcan
    <x-page-heading>{{ $contact->name }}</x-page-heading>
    @if ($contact->isOrganisation())
        <p class="mb-3"><x-badge>Organisation</x-badge> <span class="text-sm text-bend-soft">{{ $contact->first_name }} {{ $contact->last_name }} is the person we write to.</span></p>
    @endif


    @if ($carers->isNotEmpty())
        <p class="mb-2 text-sm">Looked after by
            @foreach ($carers as $carer)
                @can('see-person', $carer)
                    <a href="{{ route('register.contacts.show', $carer->id, false) }}">{{ $carer->name }}</a>@else{{ $carer->name }}@endcan{{ $loop->last ? '.' : ',' }}
            @endforeach
        </p>
    @endif
    @if ($children->isNotEmpty())
        <p class="mb-2 text-sm">Looks after:
            @foreach ($children as $child)
                <a href="{{ route('register.contacts.show', $child->id, false) }}">{{ $child->name }}</a>@if (! $loop->last), @endif
            @endforeach
        </p>
    @endif

    @can('edit-register')
        <p class="flex flex-wrap gap-2">
            <x-button :href="route('register.contacts.edit', $contact->id, false)" variant="secondary" size="sm">Edit details and groups</x-button>
        </p>
    @endcan

    <p class="mt-7 mb-3 text-sm print:hidden"><x-link data-sections-toggle>Open all</x-link></p>
    <x-collapsible-section tone="leaf" id="details">
    <x-slot:heading>Details</x-slot:heading>
    <x-card tone="leaf">
    <dl class="grid grid-cols-label gap-x-4 gap-y-1.5">
        @if ($contact->isOrganisation())
            <dt class="text-bend-soft">Organisation name</dt><dd>{{ $contact->organisation_name }}</dd>
        @endif
        <dt class="text-bend-soft">First name</dt><dd>{{ $contact->first_name }}</dd>
        <dt class="text-bend-soft">Last name</dt><dd>{{ $contact->last_name }}</dd>
        @if ($showContacts)
            <dt class="text-bend-soft">Email</dt><dd>{{ $contact->email ?? 'none' }}</dd>
            <dt class="text-bend-soft">Phone</dt><dd>{{ $contact->phone ?? 'none' }}</dd>
            <dt class="text-bend-soft">Mobile</dt><dd>{{ $contact->mobile ?? 'none' }}</dd>
            <dt class="text-bend-soft">Postal address</dt><dd class="whitespace-pre-line">{{ $contact->address ?? ($bendHome ? 'none, lives at '.$bendHome.' at Bend' : 'none') }}</dd>
            <dt class="text-bend-soft">Address for service</dt><dd class="whitespace-pre-line">{{ $contact->address_for_service ?? ($contact->address ? 'none, the postal address is used' : 'none') }}</dd>
        @endif
        @if ($showStaff)
            <dt class="text-bend-soft">Notes for staff</dt><dd class="whitespace-pre-line">{{ $contact->notes ?? 'none' }}</dd>
        @endif
    </dl>
    @unless ($showContacts)
        <x-help class="mt-3">Contact details are shown only to the person and to those whose access groups let them see contacts.</x-help>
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
    <x-slot:heading id="homes-heading">Where they live or lived</x-slot:heading>
    <x-card tone="orange">
    <x-table labelledby="homes-heading">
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
                            <a href="{{ route('register.lots.show', $lot->id, false) }}">Lot {{ $lot->lot_no }}, {{ $occupancy->household->label }}</a>
                        @else
                            Lot {{ $lot->lot_no }}, {{ $occupancy->household->label }}
                        @endcan
                    </td>
                    <td>{{ $occupancy->roleLabel() }}</td>
                    <td>@date($occupancy->moved_in)</td>
                    <td>{{ $past ? \Modules\Core\Pages\Format::date($occupancy->moved_out) : 'living here' }}</td>
                </tr>
            @empty
                <x-empty colspan="4">Not living at Bend (owner or contact only).</x-empty>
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
                        <a href="{{ route('register.lots.show', $owner->lot_id, false) }}">Lot {{ $owner->lot->lot_no }}</a>@else Lot {{ $owner->lot->lot_no }}@endcan,
                    @date($owner->owned_from) to {{ \Modules\Core\Pages\Format::date($owner->owned_to) ?? 'now' }}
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
                        <a href="{{ route('register.lots.show', $owner->lot_id, false) }}">Lot {{ $owner->lot->lot_no }}</a>@else Lot {{ $owner->lot->lot_no }}@endcan: agent of {{ $owner->contact->name }}
                </li>
            @endforeach
            @foreach ($agentFor['households'] as $record)
                <li>
                    @can('see-lot', $record->household->lot)
                        <a href="{{ route('register.lots.show', $record->household->lot_id, false) }}#household-{{ $record->household_id }}">{{ $record->household->label }}</a>@else {{ $record->household->label }}@endcan:
                    managing agent {{ $record->applies_from->toDateString() > $today ? 'from' : 'since' }} @date($record->applies_from)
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
        <x-empty>None yet.</x-empty>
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
        <x-slot:heading id="carers-heading">Carers and parents</x-slot:heading>
        <x-card tone="teal">
        @if ($carerLinks->isEmpty())
            <x-help>Nobody looks after them.</x-help>
        @else
            <x-table labelledby="carers-heading">
                <thead><tr><th>Carer or parent</th><th>From</th><th>To</th><th></th></tr></thead>
                <tbody>
                    @foreach ($carerLinks as $link)
                        @php $past = $link->to !== null && $link->to->toDateString() <= $today; @endphp
                        <tr @class(['text-bend-soft' => $past]) @if ($past) data-past="true" @endif>
                            <td><a href="{{ route('register.contacts.show', $link->carer_contact_id, false) }}">{{ $link->carer->name }}</a></td>
                            <td>@date($link->from)</td>
                            <td>{{ \Modules\Core\Pages\Format::date($link->to) ?? 'now' }}</td>
                            <td>
                                <x-form-row tight>
                                    @if ($link->to === null)
                                        <form method="POST" action="{{ route('register.carer-links.end', $link->id, false) }}" class="flex items-center gap-1">
                                            @csrf
                                            <x-input type="date" name="to" :value="$today" min="{{ $link->from->toDateString() }}" required aria-label="First day no longer looking after them" />
                                            <x-button variant="secondary">End</x-button>
                                        </form>
                                    @endif
                                    <form method="POST" action="{{ route('register.carer-links.withdraw', $link->id, false) }}" class="flex items-end gap-1">
                                        @csrf
                                        {{-- :error="null": Several forms on this page send `reason`, one for each row: a refused one's error shows at the top of the page (#215). --}}
                                        <x-field name="reason" personal-note required maxlength="200" label="Reason" aria-label="Reason for withdrawing the link" :error="null" :old="false" />
                                        <x-button variant="danger">Withdraw</x-button>
                                    </form>
                                </x-form-row>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
        @if ($contact->isOrganisation())
            <x-help class="mt-2">An organisation has no carers and looks after nobody.</x-help>
        @else
            <div class="mt-4 max-w-2xl border-t border-bend-line pt-4">
                <form method="POST" action="{{ route('register.contacts.carers.store', $contact->id, false) }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    <x-field label="Carer or parent" type="select" name="carer_contact_id" required>
                        <option value="">Pick someone</option>
                        @foreach ($carerChoices as $choice)
                            <option value="{{ $choice->id }}" @selected((string) old('carer_contact_id') === (string) $choice->id)>{{ $choice->last_name }}, {{ $choice->first_name }}</option>
                        @endforeach
                    </x-field>
                    <x-field label="From" type="date" name="from" required :value="$today" />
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
                <x-help class="mb-2">For a contact entered by mistake. Someone who lives or owns here now, or is due to move in or take over a lot, cannot be withdrawn: move them out or end the ownership first.</x-help>
                @if ($contact->hasLogin() && ! auth()->user()->isSystemAdmin())
                <p class="text-sm">{{ $contact->name }} has a log-in, which withdrawing ends, so a system admin withdraws them.</p>
                @else
                <form method="POST" action="{{ route('register.contacts.withdraw', $contact->id, false) }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    @method('PATCH')
                    <x-field label="Reason (the contact stays in the audit trail)" name="reason" personal-note required maxlength="200" :error="null" :old="false" />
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
