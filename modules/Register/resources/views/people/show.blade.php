@extends('layouts.app')
@section('title', $person->name)
@section('content')
    @can('view-register')
        <p class="text-sm text-bend-soft"><a href="/register" class="text-bend-teal underline">Who lives where</a> › {{ $person->name }}</p>
    @endcan
    <x-page-heading>{{ $person->name }}</x-page-heading>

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
                    <a href="/register/people/{{ $carer->id }}" class="text-bend-teal underline">{{ $carer->name }}</a>@else{{ $carer->name }}@endcan{{ $loop->last ? '.' : ',' }}
            @endforeach
        </p>
    @endif
    @if ($children->isNotEmpty())
        <p class="mb-2 text-sm">Looks after:
            @foreach ($children as $child)
                <a href="/register/people/{{ $child->id }}" class="text-bend-teal underline">{{ $child->name }}</a>@if (! $loop->last), @endif
            @endforeach
        </p>
    @endif

    @can('edit-register')
        <p class="flex flex-wrap gap-2">
            <a href="/register/people/{{ $person->id }}/edit" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-2 py-1 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Edit details and groups</a>
        </p>
    @endcan

    <x-section-heading>Where they live or lived</x-section-heading>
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
                            <a href="/register/lots/{{ $lot->id }}" class="text-bend-teal underline">{{ $occupancy->household->label }}</a>
                        @else
                            {{ $occupancy->household->label }}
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

    @if ($owned->isNotEmpty())
        <x-section-heading tone="teal">Owns</x-section-heading>
        <ul class="list-disc pl-5 text-sm">
            @foreach ($owned as $owner)
                <li>
                    @can('see-lot', $owner->lot)
                        <a href="/register/lots/{{ $owner->lot_id }}" class="text-bend-teal underline">Lot {{ $owner->lot->lot_no }}</a>
                    @else
                        Lot {{ $owner->lot->lot_no }}
                    @endcan
                    , {{ $owner->owned_from->format('j M Y') }} to {{ $owner->owned_to ? $owner->owned_to->format('j M Y') : 'now' }}
                </li>
            @endforeach
        </ul>
    @endif

    <x-section-heading tone="amber">Groups</x-section-heading>
    @if ($memberships->isEmpty())
        <p class="text-sm text-bend-soft">None yet.</p>
    @else
        <p class="flex flex-wrap gap-2">
            @foreach ($memberships as $membership)
                <x-badge kind="signed">{{ $membership->group->label() }}@if ($membership->group_role === 'convenor') (convenor)@endif</x-badge>
            @endforeach
        </p>
    @endif

    <x-section-heading tone="leaf">Details</x-section-heading>
    @if ($showContacts)
        <div class="flex flex-wrap gap-3">
            <x-tile label="Email">{{ $person->email ?? 'none' }}</x-tile>
            <x-tile label="Phone">{{ $person->phone ?? 'none' }}</x-tile>
            @if ($person->mobile)<x-tile label="Mobile">{{ $person->mobile }}</x-tile>@endif
            @if ($person->address)<x-tile label="Postal address">{{ $person->address }}</x-tile>@endif
        </div>
    @else
        <p class="text-sm text-bend-soft">Contact details are shown only to the Secretary, the Treasurer, the Bookkeeper, the Auditor and the person.</p>
    @endif
    @if ($showBirthDate && $person->birth_date)
        <p class="mt-3 text-sm">Birth date: {{ $person->birth_date->format('j M Y') }}</p>
    @endif

    @can('edit-register')
        <x-section-heading tone="teal">Carers and parents</x-section-heading>
        @if ($carerLinks->isEmpty())
            <p class="text-sm text-bend-soft">Nobody looks after them.</p>
        @else
            <x-table>
                <thead><tr><th>Carer or parent</th><th>From</th><th>To</th><th></th></tr></thead>
                <tbody>
                    @foreach ($carerLinks as $link)
                        @php $past = $link->to !== null && $link->to->toDateString() <= $today; @endphp
                        <tr @class(['text-bend-soft' => $past]) @if ($past) data-past="true" @endif>
                            <td><a href="/register/people/{{ $link->carer_contact_id }}" class="text-bend-teal underline">{{ $link->carer->name }}</a></td>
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
                                        <input type="text" name="reason" required maxlength="200" placeholder="Reason" aria-label="Reason for withdrawing the link" class="rounded-lg border border-bend-line bg-white px-2 py-1 text-sm">
                                        <x-button variant="danger">Withdraw</x-button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
        @if ($person->isOrganisation())
            <p class="mt-2 text-sm text-bend-soft">An organisation has no carers and looks after nobody.</p>
        @else
            <x-card tone="teal" class="mt-3 max-w-2xl">
                <form method="POST" action="/register/people/{{ $person->id }}/carers" class="flex flex-wrap items-end gap-3">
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
            </x-card>
        @endif

        <x-section-heading>Log-in</x-section-heading>
        @if ($person->access_level !== \Modules\Core\Access\AccessLevel::None)
            <p class="text-sm">
                Has a log-in ({{ $person->email }}, {{ $person->access_level->label() }}).
                @if ($person->password_set_at === null)
                    <x-badge kind="warn">invitation not yet used</x-badge>
                @endif
                @if (! $person->active)
                    <x-badge kind="warn">switched off</x-badge>
                @endif
            </p>
        @elseif ($person->isOrganisation())
            <p class="text-sm text-bend-soft">An organisation has no log-in: the person behind it logs in as themselves.</p>
        @else
            <p class="mb-2 text-sm text-bend-soft">No log-in yet.</p>
            <form method="POST" action="/register/people/{{ $person->id }}/invite">
                @csrf
                <x-button variant="secondary">Invite to log in</x-button>
            </form>
        @endif

        <x-section-heading tone="amber">Withdraw</x-section-heading>
        <x-card tone="amber" class="max-w-2xl">
            <form method="POST" action="/register/people/{{ $person->id }}/withdraw" class="flex flex-wrap items-end gap-3">
                @csrf
                <x-input label="Reason (the person stays in the audit trail)" name="reason" required maxlength="200" />
                <x-button variant="danger">Withdraw this person</x-button>
            </form>
        </x-card>
    @endcan
@endsection
