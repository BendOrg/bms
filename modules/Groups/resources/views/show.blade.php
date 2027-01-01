@extends('layouts.app')
@section('title', $group->label())
@section('content')
    <x-breadcrumb :trail="[['Community groups', route('groups.index', [], false)]]">{{ $group->label() }}</x-breadcrumb>
    <x-page-heading>{{ $group->label() }}</x-page-heading>
    <x-help class="mb-4">{{ $group->kindLabel() }}</x-help>

    @if ($join !== null && ! $group->isCommittee())
        <div class="mb-4 flex flex-wrap items-center gap-2 text-sm">
            @include('groups::partials.join', ['group' => $group])
            @if (in_array($group->id, $join['roleGroups'], true))
                <x-dialog id="step-down" title="Stop convening {{ $group->label() }}?" trigger="Step down as convenor" button>
                    <form method="POST" action="{{ route('groups.step-down', $group->id, false) }}" class="flex flex-col gap-3">
                        @csrf
                        <p>From today you no longer convene this group. You stay a member. An officer can give the role to you or someone else again.</p>
                        <x-form-actions>
                            <x-button size="sm">Step down</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </x-form-actions>
                    </form>
                </x-dialog>
            @endif
        </div>
    @endif

    {{-- Rename, move and withdraw are buttons, each form in a pop-up (#393). --}}
    @if ($canManageGroups)
        <div class="mb-2 flex flex-wrap gap-2">
            <x-dialog id="rename-group" title="Rename {{ $group->label() }}" trigger="Rename" button>
                <form method="POST" action="{{ route('groups.rename', $group->id, false) }}" class="flex flex-col gap-3">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="dialog" value="rename-group">
                    <x-field label="Name" name="name" required maxlength="150" full :value="$group->name" :returned="old('dialog') === 'rename-group'" />
                    <x-form-actions>
                        <x-button size="sm">Save the name</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
            @if ($group->kind === 'team')
                <x-dialog id="move-team" title="Move {{ $group->label() }}" trigger="Move" button>
                    <form method="POST" action="{{ route('groups.move', $group->id, false) }}" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="move-team">
                        <x-help>A team can move to another focus group, or to the Coordination Committee. Its projects and tasks go with it.</x-help>
                        <x-field type="select" label="Move to" name="parent_id" required full :returned="old('dialog') === 'move-team'">
                            @foreach ($newParents as $parent)
                                <option value="{{ $parent->id }}" @selected(old('dialog') === 'move-team' && (string) old('parent_id') === (string) $parent->id)>{{ $parent->name }}</option>
                            @endforeach
                        </x-field>
                        <x-form-actions>
                            <x-button size="sm">Move the team</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </x-form-actions>
                    </form>
                </x-dialog>
            @endif
            @if (! $group->isCommittee() && $children->isEmpty())
                @include('groups::partials.withdraw', ['action' => route('groups.withdraw', $group->id, false), 'what' => $group->name])
            @endif
        </div>
        @if ($group->isCommittee())
            <x-help class="mb-4">The Coordination Committee is the top of the tree and cannot be withdrawn.</x-help>
        @elseif ($children->isNotEmpty())
            <x-help class="mb-4">To withdraw this group, move or withdraw its teams first.</x-help>
        @else
            <x-help class="mb-4">Withdraw is for a group added by mistake, or one that has stopped. Its memberships and roles end today; nothing is deleted.</x-help>
        @endif
    @endif

    @if ($group->isCommittee())
        <x-card class="mb-6 max-w-3xl">
            <x-section-heading id="seats-heading">Officer seats</x-section-heading>
            @include('groups::partials.seats', ['seats' => $seats, 'canManageRoles' => $canManageRoles])
            @include('groups::partials.roles', ['group' => $group, 'others' => $others, 'canManageRoles' => $canManageRoles, 'roleChoices' => $roleChoices, 'people' => $people, 'organisations' => $organisations, 'representable' => $representable])
        </x-card>
    @else
        {{-- A focus group or team has one role, convenor: everyone reads who holds it here, and whoever gives roles
             makes a member convenor in the member list below (#386). --}}
        <p class="mb-6 max-w-3xl">
            @if ($others->isEmpty())
                Nobody convenes this group.
            @else
                Convened by {{ $others->map(fn ($role) => $role->contact->name.($role->until_date !== null ? ' (until '.$role->until_date->format('j M Y').')' : ''))->join(', ', ' and ') }}.
            @endif
        </p>
    @endif

    @if ($teams->isNotEmpty())
        <x-card class="mb-6 max-w-3xl">
            <x-section-heading id="teams-heading">Teams</x-section-heading>
            @include('groups::partials.teams', ['head' => $group, 'teams' => $teams])
        </x-card>
    @endif

    {{-- The committee's members are its role holders, listed in the card above (#387). --}}
    @if ($canSeeMembers && ! $group->isCommittee())
        <x-card class="mb-6 max-w-3xl">
            @include('groups::partials.members', ['group' => $group, 'memberships' => $memberships, 'held' => $held, 'canManageMembers' => $canManageMembers, 'canManageRoles' => $canManageRoles, 'people' => $people, 'convenors' => $group->isCommittee() ? collect() : $others])
        </x-card>
    @endif

    {{-- What the switched-on modules add to a group's page, such as Work hours' projects (#417). --}}
    @pageSlot('groups.group', ['group' => $group])
@endsection
