@extends('layouts.app')
@section('title', $contact->name)
@section('content')
    @can('view-contacts')
        <x-breadcrumb :trail="[['Contacts', route('register.contacts.index', [], false)]]">{{ $contact->name }}</x-breadcrumb>
    @endcan
    <x-page-heading>{{ $contact->name }}</x-page-heading>
    @if ($contact->isOrganisation())
        <p class="mb-3"><x-badge>Organisation</x-badge> <x-help as="span">{{ $contact->first_name }} {{ $contact->last_name }} is the person we write to.</x-help></p>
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

    <p class="mt-7 mb-3 print:hidden"><x-button type="button" variant="secondary" size="sm" data-sections-toggle>Open all</x-button></p>
    <x-collapsible-section tone="leaf" id="details">
    <x-slot:heading>Details</x-slot:heading>
    <x-card tone="leaf">
    <dl class="grid grid-cols-label gap-x-4 gap-y-1.5">
        @if ($contact->isOrganisation())
            <dt class="text-muted">Organisation name</dt><dd>{{ $contact->organisation_name }}</dd>
        @endif
        <dt class="text-muted">First name</dt><dd>{{ $contact->first_name }}</dd>
        <dt class="text-muted">Last name</dt><dd>{{ $contact->last_name }}</dd>
        @if ($showContacts)
            <dt class="text-muted">Email</dt><dd>{{ $contact->email ?? 'none' }}</dd>
            <dt class="text-muted">Phone</dt><dd>{{ $contact->phone ?? 'none' }}</dd>
            <dt class="text-muted">Mobile</dt><dd>{{ $contact->mobile ?? 'none' }}</dd>
            <dt class="text-muted">Postal address</dt><dd class="whitespace-pre-line">{{ $contact->address ?? ($bendHome ? 'none, lives at '.$bendHome.' at Bend' : 'none') }}</dd>
            <dt class="text-muted">Address for service</dt><dd class="whitespace-pre-line">{{ $contact->address_for_service ?? ($contact->address ? 'none, the postal address is used' : 'none') }}</dd>
        @endif
        @if ($showStaff)
            <dt class="text-muted">Notes for staff</dt><dd class="whitespace-pre-line">{{ $contact->notes ?? 'none' }}</dd>
        @endif
    </dl>
    @unless ($showContacts)
        <x-help class="mt-3">Contact details are shown only to the person and to those whose access groups let them see contacts.</x-help>
    @endunless
    </x-card>
    </x-collapsible-section>
    @pageSlot('register.contact', ['contact' => $contact])

    {{-- $isPerson: a card still shows when it already holds something, so nothing is left without a way to change it. --}}
    @if ($showStaff && ($isPerson || $contact->hasLogin()))
        <x-collapsible-section tone="orange" id="login">
        <x-slot:heading>Log-in</x-slot:heading>
        <x-card tone="orange">
        @include('register::contacts._login', ['contact' => $contact, 'error' => null])
        </x-card>
        </x-collapsible-section>
    @endif

    {{-- Where they live and the lots they own, in one card (#392). --}}
    @if ($isPerson || $occupancies->isNotEmpty() || $owned->isNotEmpty())
    <x-collapsible-section tone="orange" id="homes">
    <x-slot:heading id="homes-heading">Lives at</x-slot:heading>
    <x-card tone="orange">
    <x-table labelledby="homes-heading">
        <thead><tr><th>Lot</th><th>As</th><th>From</th><th>To</th></tr></thead>
        <tbody>
            @foreach ($occupancies as $occupancy)
                @php([$lot, $past] = [$occupancy->household->lot, $occupancy->hasMovedOutBy($today)])
                <tr @class(['text-muted' => $past]) @if ($past) data-past="true" @endif>
                    <td>
                        @can('see-lot', $lot)
                            <a href="{{ route('register.lots.show', $lot->id, false) }}">Lot {{ $lot->lot_no }}, {{ $occupancy->household->label }}</a>
                        @else
                            Lot {{ $lot->lot_no }}, {{ $occupancy->household->label }}
                        @endcan
                    </td>
                    <td>{{ $occupancy->roleLabel() }}</td>
                    <td>@date($occupancy->moved_in)</td>
                    <td>@if ($past)@date($occupancy->moved_out)@else living here @endif</td>
                </tr>
            @endforeach
            @foreach ($owned as $owner)
                <tr @class(['text-muted' => $owner->owned_to !== null && $owner->owned_to->lt($today)])>
                    <td>
                        @can('see-lot', $owner->lot)
                            <a href="{{ route('register.lots.show', $owner->lot_id, false) }}">Lot {{ $owner->lot->lot_no }}</a>
                        @else
                            Lot {{ $owner->lot->lot_no }}
                        @endcan
                    </td>
                    <td>Owns the lot</td>
                    <td>@date($owner->owned_from)</td>
                    <td>@date($owner->owned_to, 'now')</td>
                </tr>
            @endforeach
            @if ($occupancies->isEmpty() && $owned->isEmpty())
                <x-empty colspan="4">Not living at Bend (contact only).</x-empty>
            @endif
        </tbody>
    </x-table>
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
                <x-badge kind="signed">{{ $membership->group->label() }}@if (in_array($membership->group_id, $convenes, true)) (convenor)@endif</x-badge>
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
        @unless ($contact->isOrganisation())
            <div class="mb-3 flex flex-wrap gap-2">
                <x-dialog id="add-carer" title="Add a carer or parent" trigger="Add a carer or parent" button>
                    <form method="POST" action="{{ route('register.contacts.carers.store', $contact->id, false) }}" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="add-carer">
                        <x-field label="Carer or parent" type="select" name="carer_contact_id" required full :returned="old('dialog') === 'add-carer'">
                            <option value="">Pick someone</option>
                            @foreach ($carerChoices as $choice)
                                <option value="{{ $choice->id }}" @selected(old('dialog') === 'add-carer' && (string) old('carer_contact_id') === (string) $choice->id)>{{ $choice->last_name }}, {{ $choice->first_name }}</option>
                            @endforeach
                        </x-field>
                        <x-field label="From" type="date" name="from" required full :value="$today" :returned="old('dialog') === 'add-carer'" />
                        <x-form-actions>
                            <x-button size="sm">Add a carer or parent</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </x-form-actions>
                    </form>
                </x-dialog>
            </div>
        @endunless
        @if ($carerLinks->isEmpty())
            <x-help>Nobody looks after them.</x-help>
        @else
            <x-table labelledby="carers-heading">
                <thead><tr><th>Carer or parent</th><th>From</th><th>To</th><th></th></tr></thead>
                <tbody>
                    @foreach ($carerLinks as $link)
                        @php($past = $link->hasEndedBy($today))
                        <tr @class(['text-muted' => $past]) @if ($past) data-past="true" @endif>
                            <td><a href="{{ route('register.contacts.show', $link->carer_contact_id, false) }}">{{ $link->carer->name }}</a></td>
                            <td>@date($link->from)</td>
                            <td>@date($link->to, 'now')</td>
                            <td>
                                <x-form-row tight>
                                    @if ($link->to === null)
                                        <x-dialog id="end-carer-{{ $link->id }}" title="End {{ $link->carer->name }}'s care of {{ $contact->name }}" trigger="End" button>
                                            <form method="POST" action="{{ route('register.carer-links.end', $link->id, false) }}" class="flex flex-col gap-3">
                                                @csrf
                                                <input type="hidden" name="dialog" value="end-carer-{{ $link->id }}">
                                                <x-field type="date" name="to" :value="$today" min="{{ $link->from->toDateString() }}" required label="First day no longer looking after them" full :returned="old('dialog') === 'end-carer-'.$link->id" />
                                                <x-form-actions>
                                                    <x-button size="sm">End</x-button>
                                                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                                </x-form-actions>
                                            </form>
                                        </x-dialog>
                                    @endif
                                    <x-dialog id="withdraw-carer-{{ $link->id }}" title="Withdraw the link to {{ $link->carer->name }}" trigger="Withdraw" button>
                                        <form method="POST" action="{{ route('register.carer-links.withdraw', $link->id, false) }}" class="flex flex-col gap-3">
                                            @csrf
                                            <input type="hidden" name="dialog" value="withdraw-carer-{{ $link->id }}">
                                            <x-field name="reason" personal-note required maxlength="200" label="Reason" full :returned="old('dialog') === 'withdraw-carer-'.$link->id" />
                                            <x-form-actions>
                                                <x-button variant="danger" size="sm">Withdraw</x-button>
                                                <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                            </x-form-actions>
                                        </form>
                                    </x-dialog>
                                </x-form-row>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
        @if ($contact->isOrganisation())
            <x-help class="mt-2">An organisation has no carers and looks after nobody.</x-help>
        @endif
        </x-card>
        </x-collapsible-section>
        @endif

        @if ($offersWithdraw)
            <x-collapsible-section tone="amber" id="withdraw">
            <x-slot:heading>Withdraw</x-slot:heading>
            <x-card tone="amber" class="max-w-2xl">
                <x-help class="mb-2">For a contact entered by mistake. Someone who lives or owns here now, or is due to move in or take over a lot, cannot be withdrawn: move them out or end the ownership first.</x-help>
                @if ($withdrawNeedsAdmin)
                <p class="text-sm">{{ $contact->name }} has a log-in, which withdrawing ends, so a system admin withdraws them.</p>
                @else
                <x-dialog id="withdraw-contact" title="Withdraw {{ $contact->name }}" trigger="Withdraw" button>
                    <form method="POST" action="{{ route('register.contacts.withdraw', $contact->id, false) }}" class="flex flex-col gap-3">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="dialog" value="withdraw-contact">
                        <x-field label="Reason (the contact stays in the audit trail)" name="reason" personal-note required maxlength="200" full :error="null" :old="false" :returned="old('dialog') === 'withdraw-contact'" />
                        <x-form-actions>
                            <x-button variant="danger" size="sm">Withdraw this contact</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </x-form-actions>
                    </form>
                </x-dialog>
                @endif
            </x-card>
            </x-collapsible-section>
        @endif
    @endcan
    @if ($removalPanel !== null && $isPerson)
        @include('core::removals._panel', ['person' => $contact, 'panel' => $removalPanel])
    @endif
@endsection
