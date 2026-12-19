@extends('layouts.app')
@section('title', 'Access groups')
@section('content')
    <x-page-heading>Access groups</x-page-heading>
    <x-help class="mb-6">Each access group says what its members may do in BMS. A person may be in several groups and may do everything each of them allows. System admins change the groups; nothing is deleted, and every change is kept in the audit trail.</x-help>

    @if ($isAdmin)
        <div class="mb-4 flex flex-wrap gap-2">
            <x-dialog id="new-group" title="New access group" trigger="New access group" button>
                <form method="POST" action="{{ route('core.access-groups.store', [], false) }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="dialog" value="new-group">
                    <x-help>The key is short and never changes; settings and the add-many list use it. Tick what the group may do on its page once it is made.</x-help>
                    <x-field name="key" label="Key, such as garden-team" required maxlength="60" full :returned="old('dialog') === 'new-group'" />
                    <x-field name="name" label="Name" required maxlength="120" full :returned="old('dialog') === 'new-group'" />
                    <x-field name="description" type="textarea" label="What the group is for" optional maxlength="1000" rows="2" full :returned="old('dialog') === 'new-group'"></x-field>
                    <x-form-actions>
                        <x-button size="sm">Make the group</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
        </div>
    @endif

    <div class="mb-8 flex flex-col gap-4">
        @forelse ($groups as $group)
            <x-card tone="teal" id="group-{{ $group->key }}">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <x-card-title><a href="{{ route('core.access-groups.show', $group->key, false) }}" class="text-inherit">{{ $group->name }}</a>@if (in_array($group->key, $locked, true)) <x-two-step-lock label="Members must use two-step log-in" class="align-baseline" />@endif</x-card-title>
                    <x-badge kind="muted">{{ $group->members_count }} {{ \Illuminate\Support\Str::plural('member', $group->members_count) }}</x-badge>
                </div>
                @if ($group->description !== '')<x-help class="mt-1">{{ $group->description }}</x-help>@endif
            </x-card>
        @empty
            <x-help>There is no access group yet.</x-help>
        @endforelse
    </div>

    @if ($withdrawn->isNotEmpty())
        <x-section-heading tone="amber">Withdrawn</x-section-heading>
        <ul class="mb-8 list-disc pl-6 text-sm">
            @foreach ($withdrawn as $group)
                <li><a href="{{ route('core.access-groups.show', $group->key, false) }}">{{ $group->name }}</a> <span class="text-muted">({{ $group->key }}): {{ $group->withdrawal_reason }}</span></li>
            @endforeach
        </ul>
    @endif
@endsection
