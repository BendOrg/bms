@extends('layouts.app')
@section('title', 'Community groups')
@section('content')
    <x-page-heading>Community groups</x-page-heading>
    <x-help class="mb-4 max-w-3xl">The Coordination Committee, its focus groups and their teams, with the people to ask in each. People tick the groups they belong to on their own details.@if ($canManage) Here you add a group, rename it and withdraw it; a group's page gives its roles.@endif</x-help>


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

    @if (! $canManage)
        {{-- Adding groups is for whoever manages them. --}}
    @elseif ($committee === null)
        <x-card tone="teal" class="max-w-2xl">
            <x-section-heading>Add the Coordination Committee</x-section-heading>
            <x-help class="mb-3">The Coordination Committee is the top of the tree. Focus groups and teams are added once it is there.</x-help>
            <form method="POST" action="{{ route('groups.store', [], false) }}" class="flex flex-col gap-3">
                @csrf
                <input type="hidden" name="kind" value="committee">
                <x-field label="Name" name="name" required maxlength="150" full :value="old('name', 'Coordination Committee')" />
                <div><x-button>Add the Coordination Committee</x-button></div>
            </form>
        </x-card>
    @else
        <div class="flex max-w-2xl flex-col gap-6">
            <x-card tone="teal">
                <x-section-heading>Add a focus group</x-section-heading>
                <form method="POST" action="{{ route('groups.store', [], false) }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="kind" value="focus_group">
                    <input type="hidden" name="parent_id" value="{{ $committee->id }}">
                    <x-field label="Name" name="name" required maxlength="150" full />
                    <div><x-button>Add the focus group</x-button></div>
                </form>
            </x-card>
            <x-card tone="teal">
                <x-section-heading>Add a team</x-section-heading>
                <form method="POST" action="{{ route('groups.store', [], false) }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="kind" value="team">
                    <x-field label="Name" name="name" required maxlength="150" full />
                    <x-field type="select" label="Under" name="parent_id" required full>
                        @foreach ($teamParents as $parent)
                            <option value="{{ $parent->id }}" @selected((int) old('parent_id') === $parent->id)>{{ $parent->name }}</option>
                        @endforeach
                    </x-field>
                    <div><x-button>Add the team</x-button></div>
                </form>
            </x-card>
        </div>
    @endif
@endsection
