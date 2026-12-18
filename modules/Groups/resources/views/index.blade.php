@extends('layouts.app')
@section('title', 'Community groups')
@section('content')
    <x-page-heading>Community groups</x-page-heading>
    <x-help class="mb-4 max-w-3xl">The Coordination Committee, its focus groups and their teams. People tick the groups they belong to on their own details; here you add a group, rename it, withdraw it, and name its convenors.</x-help>


    @if ($groups->isEmpty())
        <x-empty class="mb-6">No groups yet.</x-empty>
    @else
        <x-table class="mb-6" label="Community groups">
            <thead><tr><th>Group</th><th>Kind</th><th>Members</th><th>Convenors</th></tr></thead>
            <tbody>
                @foreach ($groups as $group)
                    <tr>
                        <td><a href="{{ route('groups.show', $group->id, false) }}">{{ $group->label() }}</a></td>
                        <td>{{ $group->kindLabel() }}</td>
                        <td class="tabular-nums">{{ $group->memberships_count }}</td>
                        <td>
                            @forelse ($convenors[$group->id] ?? [] as $role)
                                {{ $role->contact->name }}{{ $loop->last ? '' : ',' }}
                            @empty
                                @unless ($group->isCommittee())<x-badge kind="warn">no convenor</x-badge>@endunless
                            @endforelse
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif

    @if ($committee === null)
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
