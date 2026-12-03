@extends('layouts.app')
@section('title', $person->name())
@section('content')
    @can('view-register')
        <p class="text-sm text-bend-soft"><a href="/register" class="text-bend-teal underline">Who lives where</a> › {{ $person->name() }}</p>
    @endcan
    <x-page-heading>{{ $person->name() }}</x-page-heading>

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

    @if ($person->carer)
        <p class="mb-2 text-sm">Looked after by
            @can('see-person', $person->carer)
                <a href="/register/people/{{ $person->carer->id }}" class="text-bend-teal underline">{{ $person->carer->name() }}</a>.
            @else
                {{ $person->carer->name() }}.
            @endcan
        </p>
    @endif
    @if ($children->isNotEmpty())
        <p class="mb-2 text-sm">Looks after:
            @foreach ($children as $child)
                <a href="/register/people/{{ $child->id }}" class="text-bend-teal underline">{{ $child->name() }}</a>@if (! $loop->last), @endif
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
            @if ($person->postal_address)<x-tile label="Postal address">{{ $person->postal_address }}</x-tile>@endif
        </div>
    @else
        <p class="text-sm text-bend-soft">Contact details are shown only to the Secretary, the Treasurer, the Bookkeeper, the Auditor and the person.</p>
    @endif
    @if ($showBirthDate && $person->birth_date)
        <p class="mt-3 text-sm">Birth date: {{ $person->birth_date->format('j M Y') }}</p>
    @endif

    @can('edit-register')
        <x-section-heading>Log-in</x-section-heading>
        @if ($person->user)
            <p class="text-sm">
                Has a log-in ({{ $person->user->email }}, {{ $person->user->access_level->label() }}).
                @if ($person->user->password_set_at === null)
                    <x-badge kind="warn">invitation not yet used</x-badge>
                @endif
                @if (! $person->user->active)
                    <x-badge kind="warn">switched off</x-badge>
                @endif
            </p>
        @else
            <p class="mb-2 text-sm text-bend-soft">No log-in yet.</p>
            <form method="POST" action="/register/people/{{ $person->id }}/invite">
                @csrf
                <x-button variant="secondary">Invite to log in</x-button>
            </form>
            @if ($linkable->isNotEmpty())
                <form method="POST" action="/register/people/{{ $person->id }}/link-login" class="mt-3 flex flex-wrap items-end gap-2">
                    @csrf
                    <x-input label="Or link a log-in they already have" type="select" name="user_id" required>
                        <option value="">Choose a log-in</option>
                        @foreach ($linkable as $login)
                            <option value="{{ $login->id }}">{{ $login->name }} ({{ $login->email }}, {{ $login->access_level->label() }})</option>
                        @endforeach
                    </x-input>
                    <x-button variant="secondary">Link</x-button>
                </form>
            @endif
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
