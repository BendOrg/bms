@extends('layouts.app')
@section('title', 'Community groups')
@section('content')
    <x-page-heading>Community groups</x-page-heading>
    <x-help class="mb-4 max-w-3xl">Focus groups, teams and committees. People tick the groups they belong to on their own details; here you add a group, rename it, withdraw it, and name its convenors.</x-help>

    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif

    @if ($groups->isEmpty())
        <x-empty class="mb-6">No groups yet.</x-empty>
    @else
        <x-table class="mb-6" label="Community groups">
            <thead><tr><th>Group</th><th>Kind</th><th>Members</th><th>Convenors</th></tr></thead>
            <tbody>
                @foreach ($groups as $group)
                    <tr>
                        <td><a href="{{ route('register.groups.show', $group->id, false) }}">{{ $group->label() }}</a></td>
                        <td>{{ \Modules\Register\Models\Group::KINDS[$group->kind] ?? $group->kind }}</td>
                        <td class="tabular-nums">{{ $group->memberships_count }}</td>
                        <td>
                            @forelse ($convenors[$group->id] ?? [] as $membership)
                                {{ $membership->contact->name }}{{ $loop->last ? '' : ',' }}
                            @empty
                                <x-badge kind="warn">no convenor</x-badge>
                            @endforelse
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif

    <x-card tone="teal" class="max-w-2xl">
        <x-section-heading>Add a group</x-section-heading>
        <form method="POST" action="{{ route('register.groups.store', [], false) }}" class="flex flex-col gap-3">
            @csrf
            <x-field label="Name" name="name" required maxlength="150" full />
            <x-field type="select" label="Kind" name="kind" required full>
                @foreach (\Modules\Register\Models\Group::KINDS as $key => $label)
                    <option value="{{ $key }}" @selected(old('kind') === $key)>{{ $label }}</option>
                @endforeach
            </x-field>
            <x-field type="select" label="Within another group (optional)" name="parent_id" full>
                <option value="">None</option>
                @foreach ($parents as $parent)
                    <option value="{{ $parent->id }}" @selected((int) old('parent_id') === $parent->id)>{{ $parent->name }}</option>
                @endforeach
            </x-field>
            <div><x-button>Add the group</x-button></div>
        </form>
    </x-card>
@endsection
