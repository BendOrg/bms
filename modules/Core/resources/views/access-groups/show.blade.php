@extends('layouts.app')
@section('title', $group->name)
@section('content')
    @php
        $current = $group->withdrawn_at === null;
        $mayChange = $isAdmin && $current;
    @endphp
    <p class="text-sm text-bend-soft"><a href="{{ route('core.access-groups.index', [], false) }}">Access groups</a> › {{ $group->name }}</p>
    <x-page-heading>{{ $group->name }}</x-page-heading>
    <p class="mb-2 text-sm text-bend-soft">Key <code>{{ $group->key }}</code>@if ($group->description !== '') · {{ $group->description }}@endif</p>
    @unless ($current)
        <x-flash warn>Withdrawn on @date($group->withdrawn_at->timezone(config('app.timezone'))): {{ $group->withdrawal_reason }}. It gives its members nothing.</x-flash>
    @endunless
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash kind="error">{{ $errors->first() }}</x-flash>
    @endif

    <p class="mt-4 mb-3 text-sm print:hidden"><button type="button" data-sections-toggle class="text-bend-teal underline">Open all</button></p>

    <x-collapsible-section tone="leaf" id="members" :summary="$members->count().' '.\Illuminate\Support\Str::plural('member', $members->count())">
        <x-slot:heading>Members</x-slot:heading>
        <x-card tone="leaf">
            @if ($members->isEmpty())
                <p class="mb-4 text-sm text-bend-soft">Nobody is in this group.</p>
            @else
                <x-table class="mb-4">
                    <thead><tr><th>Name</th><th>Since</th>@if ($canManage)<th></th>@endif</tr></thead>
                    <tbody>
                        @foreach ($members as $member)
                            <tr>
                                <td><a href="{{ route('register.contacts.show', $member->contact_id, false) }}">{{ $member->contact->list_name }}</a>@if (in_array($member->contact_id, $twoStepIds, true)) <x-two-step-lock label="Uses two-step log-in" class="align-baseline" />@endif</td>
                                <td>@date($member->created_at->timezone(config('app.timezone')))</td>
                                @if ($canManage)
                                    <td>
                                        @unless ($member->contact_id === auth()->id())
                                            <details data-print-closed class="print:hidden">
                                                <summary class="cursor-pointer font-semibold text-bend-teal focus-visible:outline-2 focus-visible:outline-bend-teal">Remove…</summary>
                                                <form method="POST" action="{{ route('core.access-groups.members.remove', $group->key, false) }}" class="mt-1 flex items-end gap-1">
                                                    @csrf
                                                    <input type="hidden" name="contact_id" value="{{ $member->contact_id }}">
                                                    <x-field name="reason" personal-note required maxlength="200" label="Reason" aria-label="Reason for removing {{ $member->contact->name }}" :error="null" :old="false" />
                                                    <x-button variant="secondary" size="sm">Remove</x-button>
                                                </form>
                                            </details>
                                        @endunless
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            @endif

            @if ($canManage)
                <form method="POST" action="{{ route('core.access-groups.members.add', $group->key, false) }}" class="flex flex-wrap items-end gap-2">
                    @csrf
                    <x-field name="contact_id" type="select" label="Add a member" required :error="null">
                        <option value="">Pick someone with a log-in</option>
                        @foreach ($candidates as $candidate)
                            <option value="{{ $candidate->id }}">{{ $candidate->list_name }}</option>
                        @endforeach
                    </x-field>
                    <x-button size="sm">Add</x-button>
                </form>
            @endif
        </x-card>
    </x-collapsible-section>

    <x-section-heading tone="teal">What the group may do</x-section-heading>
    <p class="mb-3 text-sm text-bend-soft">"Reads" only shows things; "changes" also changes them. @if ($mayChange) A tick takes effect at once; taking one away needs a reason. @endif</p>
    @if ($locked !== [])
        <p class="mb-3 text-sm text-bend-soft">Members must use two-step log-in because of: {{ collect($locked)->map(fn ($a) => $a->label)->implode(', ') }}</p>
    @endif
    @foreach ($byModule as $module)
        @php($tickedHere = collect($module['abilities'])->filter(fn ($a) => in_array($a->key, $ticked, true))->count())
        <x-collapsible-section :tone="$module['on'] ? 'teal' : 'amber'" id="module-{{ \Illuminate\Support\Str::slug($module['name']) }}"
            :summary="$tickedHere.' of '.count($module['abilities']).' ticked'.($module['on'] ? '' : ' · module switched off')">
            <x-slot:heading>{{ $module['name'] }}</x-slot:heading>
            <x-card :tone="$module['on'] ? 'leaf' : 'amber'">
                <ul class="flex flex-col divide-y divide-bend-line">
                    @foreach ($module['abilities'] as $ability)
                        @php($has = in_array($ability->key, $ticked, true))
                        <li id="ability-{{ $ability->key }}" class="flex flex-wrap items-start gap-x-3 gap-y-1 py-2 text-sm">
                            <input type="checkbox" disabled @checked($has) aria-label="{{ $ability->label }}: {{ $has ? 'ticked' : 'not ticked' }}" class="mt-1">
                            <div class="min-w-60 flex-1">
                                <span class="font-semibold">{{ $ability->label }}</span>
                                @unless ($ability->selfService || $ability->objectRule)<x-two-step-lock />@endunless
                                <x-badge :kind="$ability->changes ? 'warn' : 'muted'">{{ $ability->changes ? 'changes' : 'reads' }}</x-badge>
                                @unless ($module['on'])<span class="text-bend-soft">(module switched off)</span>@endunless
                                <p class="text-bend-soft">{{ $ability->description }}</p>
                            </div>
                            @if ($mayChange)
                                @if ($has)
                                    <details data-print-closed class="rounded-lg border border-bend-line bg-white/60 print:hidden">
                                        <summary class="cursor-pointer px-2 py-1 font-semibold text-bend-teal focus-visible:outline-2 focus-visible:outline-bend-teal">Untick…</summary>
                                        <form method="POST" action="{{ route('core.access-groups.untick', $group->key, false) }}" class="flex items-end gap-1 px-2 pb-2">
                                            @csrf
                                            <input type="hidden" name="ability" value="{{ $ability->key }}">
                                            <x-field name="reason" personal-note required maxlength="200" label="Reason" aria-label="Reason for taking away {{ $ability->label }}" :error="null" :old="false" />
                                            <x-button variant="secondary" size="sm">Take away</x-button>
                                        </form>
                                    </details>
                                @else
                                    <form method="POST" action="{{ route('core.access-groups.tick', $group->key, false) }}">
                                        @csrf
                                        <input type="hidden" name="ability" value="{{ $ability->key }}">
                                        <x-button variant="secondary" size="sm">Tick</x-button>
                                    </form>
                                @endif
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-card>
        </x-collapsible-section>
    @endforeach


    @if ($mayChange)
        <x-collapsible-section tone="amber" id="rename">
            <x-slot:heading>Rename</x-slot:heading>
            <x-card tone="amber">
            <form method="POST" action="{{ route('core.access-groups.update', $group->key, false) }}" class="flex flex-col gap-3">
                    @csrf
                    @method('PATCH')
                    <x-field name="name" label="Name" required maxlength="120" full :value="$group->name" :error="null" />
                    <x-field name="description" type="textarea" label="What the group is for" maxlength="1000" rows="2" full :error="null" :value="$group->description"></x-field>
                    <div><x-button size="sm">Save</x-button></div>
                </form>
            </x-card>
        </x-collapsible-section>
        <x-collapsible-section tone="amber" id="withdraw">
            <x-slot:heading>Withdraw this group</x-slot:heading>
            <x-card tone="amber">
            <form method="POST" action="{{ route('core.access-groups.withdraw', $group->key, false) }}" class="flex flex-col gap-3">
                    @csrf
                    <p class="text-sm">Its {{ $members->count() }} {{ \Illuminate\Support\Str::plural('member', $members->count()) }} lose everything it gives them at once. The group, its key and its history stay.</p>
                    <x-field name="reason" personal-note required maxlength="200" label="Why? (shown in the audit trail)" :error="null" :old="false" />
                    <div><x-button variant="danger" size="sm">Withdraw {{ $group->name }}</x-button></div>
                </form>
            </x-card>
        </x-collapsible-section>
    @endif
@endsection
