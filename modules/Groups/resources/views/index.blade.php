@extends('layouts.app')
@section('title', 'Community groups')
@section('content')
    <x-page-heading>Community groups</x-page-heading>
    <x-help class="mb-4 max-w-3xl">The Coordination Committee, its focus groups and their teams, with the people to ask in each. People tick the groups they belong to on their own details.@if ($canManage) Here you add a group, rename it and withdraw it; a group's page gives its roles.@endif</x-help>


    {{-- Adding a group is a button at the top of the list, its form in a pop-up (#393). --}}
    @if ($canManage)
        <div class="mb-4 flex flex-wrap gap-2">
            @if ($committee === null)
                <x-dialog id="add-committee" title="Add the Coordination Committee" trigger="Add the Coordination Committee" button>
                    <form method="POST" action="{{ route('groups.store', [], false) }}" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="add-committee">
                        <input type="hidden" name="kind" value="committee">
                        <x-help>The Coordination Committee is the top of the tree. Focus groups and teams are added once it is there.</x-help>
                        <x-field label="Name" name="name" required maxlength="150" full :value="old('dialog') === 'add-committee' ? old('name') : 'Coordination Committee'" :returned="old('dialog') === 'add-committee'" />
                        <x-form-actions>
                            <x-button size="sm">Add the Coordination Committee</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </x-form-actions>
                    </form>
                </x-dialog>
            @else
                <x-dialog id="add-focus-group" title="Add a focus group" trigger="Add a focus group" button>
                    <form method="POST" action="{{ route('groups.store', [], false) }}" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="add-focus-group">
                        <input type="hidden" name="kind" value="focus_group">
                        <input type="hidden" name="parent_id" value="{{ $committee->id }}">
                        <x-field label="Name" name="name" required maxlength="150" full :returned="old('dialog') === 'add-focus-group'" />
                        <x-form-actions>
                            <x-button size="sm">Add the focus group</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </x-form-actions>
                    </form>
                </x-dialog>
                <x-dialog id="add-team" title="Add a team" trigger="Add a team" button>
                    <form method="POST" action="{{ route('groups.store', [], false) }}" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="add-team">
                        <input type="hidden" name="kind" value="team">
                        <x-field label="Name" name="name" required maxlength="150" full :returned="old('dialog') === 'add-team'" />
                        <x-field type="select" label="Under" name="parent_id" required full :returned="old('dialog') === 'add-team'">
                            @foreach ($teamParents as $parent)
                                <option value="{{ $parent->id }}" @selected(old('dialog') === 'add-team' && (int) old('parent_id') === $parent->id)>{{ $parent->name }}</option>
                            @endforeach
                        </x-field>
                        <x-form-actions>
                            <x-button size="sm">Add the team</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </x-form-actions>
                    </form>
                </x-dialog>
            @endif
        </div>
    @endif

    @if ($groups->isEmpty())
        <x-empty class="mb-6">No groups yet.</x-empty>
    @else
        <x-table class="mb-6" label="Community groups">
            <thead><tr><th>Group</th><th>Kind</th>@if ($counts !== null)<th>Members</th>@endif<th>Convenors and representatives</th></tr></thead>
            <tbody>
                @foreach ($groups as $group)
                    <tr>
                        <td><a href="{{ route('groups.show', $group->id, false) }}">{{ $group->label() }}</a></td>
                        <td>{{ $group->kindLabel() }}</td>
                        @if ($counts !== null)<td class="tabular-nums">{{ $counts[$group->id] ?? 0 }}</td>@endif
                        <td>
                            @forelse ($holders[$group->id] ?? [] as $role)
                                {{ $role->contact->name }}@if ($role->represents_group_id !== null || $role->represents_contact_id !== null) <span class="text-muted">(represents {{ $role->representsGroup?->label() ?? $role->representsContact?->name }})</span>@endif{{ $loop->last ? '' : ',' }}
                            @empty
                                @unless ($group->isCommittee())<x-badge kind="warn">no convenor</x-badge>@endunless
                            @endforelse
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
