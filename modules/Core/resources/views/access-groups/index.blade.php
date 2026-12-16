@extends('layouts.app')
@section('title', 'Access groups')
@section('content')
    <x-page-heading>Access groups</x-page-heading>
    <p class="mb-6 text-sm text-bend-soft">Each access group says what its members may do in BMS. A person may be in several groups and may do everything each of them allows. System admins change the groups; nothing is deleted, and every change is kept in the audit trail.</p>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif

    <div class="mb-8 flex flex-col gap-4">
        @forelse ($groups as $group)
            <x-card tone="teal" id="group-{{ $group->key }}">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h3 class="text-lg font-semibold text-bend-teal-dark"><a href="/access-groups/{{ $group->key }}" class="underline">{{ $group->name }}</a>@if (in_array($group->key, $locked, true)) <x-two-step-lock label="Members must use two-step log-in" class="align-baseline" />@endif</h3>
                    <x-badge kind="muted">{{ $group->members_count }} {{ \Illuminate\Support\Str::plural('member', $group->members_count) }}</x-badge>
                </div>
                @if ($group->description !== '')<p class="mt-1 text-sm text-bend-soft">{{ $group->description }}</p>@endif
            </x-card>
        @empty
            <p class="text-sm text-bend-soft">There is no access group yet.</p>
        @endforelse
    </div>

    @if ($withdrawn->isNotEmpty())
        <x-section-heading tone="amber">Withdrawn</x-section-heading>
        <ul class="mb-8 list-disc pl-6 text-sm">
            @foreach ($withdrawn as $group)
                <li><a href="/access-groups/{{ $group->key }}" class="text-bend-teal underline">{{ $group->name }}</a> <span class="text-bend-soft">({{ $group->key }}): {{ $group->withdrawal_reason }}</span></li>
            @endforeach
        </ul>
    @endif

    @if (auth()->user()->isSystemAdmin())
        @php($failed = $errors->any())
        <x-collapsible-section tone="amber" id="new-group" :open="$failed">
            <x-slot:heading>New access group</x-slot:heading>
            <p class="mb-3 text-sm text-bend-soft">The key is short and never changes; settings and the add-many list use it. Tick what the group may do on its page once it is made.</p>
            <form method="POST" action="{{ route('access-groups.store', [], false) }}" @if ($failed) data-return-here @endif class="flex max-w-xl flex-col gap-3">
                @csrf
                <x-input name="key" label="Key, such as garden-team" required maxlength="60" :value="old('key')" :error="$errors->first('key')" />
                <x-input name="name" label="Name" required maxlength="120" full :value="old('name')" :error="$errors->first('name')" />
                <x-input name="description" type="textarea" label="What the group is for" maxlength="1000" rows="2" full :error="$errors->first('description')">{{ old('description') }}</x-input>
                <div><x-button>Make the group</x-button></div>
            </form>
        </x-collapsible-section>
    @endif
@endsection
