@extends('layouts.app')
@section('title', $group->label())
@section('content')
    <x-breadcrumb :trail="[['Community groups', route('groups.index', [], false)]]">{{ $group->label() }}</x-breadcrumb>
    <x-page-heading>{{ $group->label() }}</x-page-heading>
    <x-help class="mb-4">{{ $group->kindLabel() }}</x-help>

    <x-card class="mb-6 max-w-3xl">
        @if ($group->isCommittee())
            <x-section-heading id="seats-heading">Officer seats</x-section-heading>
            @include('groups::partials.seats', ['seats' => $seats, 'canManageRoles' => $canManageRoles])
        @endif
        @include('groups::partials.roles', ['group' => $group, 'others' => $others, 'canManageRoles' => $canManageRoles, 'roleChoices' => $roleChoices, 'people' => $people, 'organisations' => $organisations, 'representable' => $representable])
    </x-card>

    @if ($canSeeMembers)
        <x-card class="mb-6 max-w-3xl">
            @include('groups::partials.members', ['group' => $group, 'memberships' => $memberships, 'held' => $held, 'canManageMembers' => $canManageMembers, 'canManageRoles' => $canManageRoles, 'people' => $people, 'requests' => $requests])
        </x-card>
    @endif

    @if ($canManageGroups)
    <x-card tone="teal" class="mb-6 max-w-2xl">
        <x-section-heading>Rename</x-section-heading>
        <x-form-row as="form" tight method="POST" action="{{ route('groups.rename', $group->id, false) }}">
            @csrf
            @method('PATCH')
            <x-field label="Name" name="name" required maxlength="150" :value="$group->name" />
            <x-button size="sm">Save the name</x-button>
        </x-form-row>
    </x-card>

    @if ($group->kind === 'team')
        <x-card tone="teal" class="mb-6 max-w-2xl">
            <x-section-heading>Move</x-section-heading>
            <x-help class="mb-2">A team can move to another focus group, or to the Coordination Committee. Its projects and tasks go with it.</x-help>
            <x-form-row as="form" tight method="POST" action="{{ route('groups.move', $group->id, false) }}">
                @csrf
                <x-field type="select" label="Move to" name="parent_id" required>
                    @foreach ($newParents as $parent)
                        <option value="{{ $parent->id }}">{{ $parent->name }}</option>
                    @endforeach
                </x-field>
                <x-button size="sm">Move the team</x-button>
            </x-form-row>
        </x-card>
    @endif

    @if ($group->isCommittee())
        <x-card class="max-w-2xl">
            <x-section-heading>Withdraw</x-section-heading>
            <x-help>The Coordination Committee is the top of the tree and cannot be withdrawn.</x-help>
        </x-card>
    @else
    <x-card class="max-w-2xl">
        <x-section-heading>Withdraw</x-section-heading>
        @if ($children->isNotEmpty())
            <x-help>Groups within this one are still current ({{ $children->pluck('name')->join(', ') }}). Withdraw them first.</x-help>
        @else
            <x-help class="mb-2">For a group added by mistake, or one that has stopped. Its memberships and roles end today; nothing is deleted.</x-help>
            {{-- The register's "Withdraw (a mistake)" control, kept here as Groups sits below the register. --}}
            <details data-print-closed class="inline-block text-left text-sm print:hidden">
                <summary class="cursor-pointer text-muted underline">Withdraw (a mistake)</summary>
                <form method="POST" action="{{ route('groups.withdraw', $group->id, false) }}" class="mt-1 flex flex-wrap items-end gap-1">
                    @csrf
                    {{-- :error="null": a refused withdrawal's error shows at the top of the page (#215). --}}
                    <x-field name="reason" personal-note required maxlength="200" label="Reason" aria-label="Reason for withdrawing {{ $group->name }}" :error="null" :old="false" />
                    <x-button variant="danger" size="sm">Withdraw</x-button>
                </form>
            </details>
        @endif
    </x-card>
    @endif
    @endif
@endsection
