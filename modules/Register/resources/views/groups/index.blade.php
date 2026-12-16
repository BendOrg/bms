@extends('layouts.app')
@section('title', 'Community groups')
@section('content')
    <x-page-heading>Community groups</x-page-heading>
    <p class="mb-4 max-w-3xl text-sm text-bend-soft">Focus groups, teams and committees. People tick the groups they belong to on their own details; here you add a group, rename it, withdraw it, and name its convenors.</p>

    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif

    @if ($groups->isEmpty())
        <p class="mb-6 text-sm text-bend-soft">No groups yet.</p>
    @else
        <x-table class="mb-6">
            <thead><tr><th>Group</th><th>Kind</th><th>Members</th><th>Convenors</th></tr></thead>
            <tbody>
                @foreach ($groups as $group)
                    <tr>
                        <td><a href="/register/groups/{{ $group->id }}" class="text-bend-teal underline">{{ $group->label() }}</a></td>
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
        <form method="POST" action="/register/groups" class="flex flex-col gap-3">
            @csrf
            <x-input label="Name" name="name" required maxlength="150" full :value="old('name')" :error="$errors->first('name')" />
            <x-input type="select" label="Kind" name="kind" required full :error="$errors->first('kind')">
                @foreach (\Modules\Register\Models\Group::KINDS as $key => $label)
                    <option value="{{ $key }}" @selected(old('kind') === $key)>{{ $label }}</option>
                @endforeach
            </x-input>
            <x-input type="select" label="Within another group (optional)" name="parent_id" full :error="$errors->first('parent_id')">
                <option value="">None</option>
                @foreach ($parents as $parent)
                    <option value="{{ $parent->id }}" @selected((int) old('parent_id') === $parent->id)>{{ $parent->name }}</option>
                @endforeach
            </x-input>
            <div><x-button>Add the group</x-button></div>
        </form>
    </x-card>
@endsection
