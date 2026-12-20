@extends('layouts.app')
@section('title', $group->name)
@section('content')
    <x-breadcrumb :trail="[['Access groups', route('core.access-groups.index', [], false)]]">{{ $group->name }}</x-breadcrumb>
    <x-page-heading>{{ $group->name }}</x-page-heading>
    <x-help class="mb-2">Key <code>{{ $group->key }}</code>@if ($group->description !== '') · {{ $group->description }}@endif</x-help>
    @if ($group->withdrawn_at !== null)
        <x-flash warn>Withdrawn on @localDate($group->withdrawn_at): {{ $group->withdrawal_reason }}. It gives its members nothing.</x-flash>
    @endif

    @if ($mayChange)
        <div class="mt-4 flex flex-wrap gap-2">
            <x-dialog id="rename-group" title="Rename" trigger="Rename" button>
                <form method="POST" action="{{ route('core.access-groups.update', $group->key, false) }}" class="flex flex-col gap-3">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="dialog" value="rename-group">
                    <x-field name="name" label="Name" required maxlength="120" full :value="$group->name" :returned="old('dialog') === 'rename-group'" />
                    <x-field name="description" type="textarea" label="What the group is for" optional maxlength="1000" rows="2" full :value="$group->description" :returned="old('dialog') === 'rename-group'"></x-field>
                    <x-form-actions>
                        <x-button size="sm">Save</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
            <x-dialog id="withdraw-group" title="Withdraw this group" trigger="Withdraw" button>
                <form method="POST" action="{{ route('core.access-groups.withdraw', $group->key, false) }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="dialog" value="withdraw-group">
                    <p class="text-sm">Its {{ $members->count() }} {{ \Illuminate\Support\Str::plural('member', $members->count()) }} lose everything it gives them at once. The group, its key and its history stay.</p>
                    <x-field name="reason" personal-note required maxlength="200" label="Why? (shown in the audit trail)" full :returned="old('dialog') === 'withdraw-group'" />
                    <x-form-actions>
                        <x-button variant="danger" size="sm">Withdraw {{ $group->name }}</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
        </div>
    @endif

    <p class="mt-4 mb-3 print:hidden"><x-button type="button" variant="secondary" size="sm" data-sections-toggle>Open all</x-button></p>

    <x-collapsible-section tone="leaf" id="members" :summary="$members->count().' '.\Illuminate\Support\Str::plural('member', $members->count())">
        <x-slot:heading id="members-heading">Members</x-slot:heading>
        <x-card tone="leaf">
            @if ($canManage)
                <div class="mb-3 flex flex-wrap gap-2">
                    <x-dialog id="add-member" title="Add a member" trigger="Add a member" button>
                        <form method="POST" action="{{ route('core.access-groups.members.add', $group->key, false) }}" class="flex flex-col gap-3">
                            @csrf
                            <input type="hidden" name="dialog" value="add-member">
                            <x-field name="contact_id" type="select" label="Who" required full :returned="old('dialog') === 'add-member'">
                                <option value="">Pick someone with a log-in</option>
                                @foreach ($candidates as $candidate)
                                    <option value="{{ $candidate->id }}" @selected(old('dialog') === 'add-member' && (int) old('contact_id') === $candidate->id)>{{ $candidate->list_name }}</option>
                                @endforeach
                            </x-field>
                            <x-form-actions>
                                <x-button size="sm">Add</x-button>
                                <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                            </x-form-actions>
                        </form>
                    </x-dialog>
                </div>
            @endif
            @if ($members->isEmpty())
                <x-help class="mb-4">Nobody is in this group.</x-help>
            @else
                <x-table class="mb-4" labelledby="members-heading">
                    <thead><tr><th>Name</th><th>Since</th>@if ($canManage)<th></th>@endif</tr></thead>
                    <tbody>
                        @foreach ($members as $member)
                            <tr>
                                <td>@if ($memberPages[$member->contact_id])<a href="{{ $memberPages[$member->contact_id] }}">{{ $member->contact->list_name }}</a>@else{{ $member->contact->list_name }}@endif @if (in_array($member->contact_id, $twoStepIds, true)) <x-two-step-lock label="Uses two-step log-in" class="align-baseline" />@endif</td>
                                <td>@localDate($member->created_at)</td>
                                @if ($canManage)
                                    <td>
                                        @if (in_array($member->contact_id, $removable, true))
                                            <x-dialog id="remove-member-{{ $member->contact_id }}" title="Remove {{ $member->contact->name }} from {{ $group->name }}" trigger="Remove" button>
                                                <form method="POST" action="{{ route('core.access-groups.members.remove', $group->key, false) }}" class="flex flex-col gap-3">
                                                    @csrf
                                                    <input type="hidden" name="contact_id" value="{{ $member->contact_id }}">
                                                    <input type="hidden" name="dialog" value="remove-member-{{ $member->contact_id }}">
                                                    <x-field name="reason" personal-note required maxlength="200" label="Reason" full :returned="old('dialog') === 'remove-member-'.$member->contact_id" />
                                                    <x-form-actions>
                                                        <x-button size="sm">Remove</x-button>
                                                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                                    </x-form-actions>
                                                </form>
                                            </x-dialog>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            @endif

        </x-card>
    </x-collapsible-section>

    <x-section-heading tone="teal">What the group may do</x-section-heading>
    <x-help class="mb-3">"Reads" only shows things; "changes" also changes them. @if ($mayChange) A tick takes effect at once; taking one away needs a reason. @endif</x-help>
    @if ($locked !== [])
        <x-help class="mb-3">Members must use two-step log-in because of: {{ collect($locked)->map(fn ($a) => $a->label)->implode(', ') }}</x-help>
    @endif
    @foreach ($byModule as $module)
        @php($tickedHere = collect($module['abilities'])->filter(fn ($a) => in_array($a->key, $ticked, true))->count())
        <x-collapsible-section :tone="$module['on'] ? 'teal' : 'amber'" id="module-{{ \Illuminate\Support\Str::slug($module['name']) }}"
            :summary="$tickedHere.' of '.count($module['abilities']).' ticked'.($module['on'] ? '' : ' · module switched off')">
            <x-slot:heading>{{ $module['name'] }}</x-slot:heading>
            <x-card :tone="$module['on'] ? 'leaf' : 'amber'">
                <ul class="flex flex-col divide-y divide-divider">
                    @foreach ($module['abilities'] as $ability)
                        @php($has = in_array($ability->key, $ticked, true))
                        <li id="ability-{{ $ability->key }}" class="flex flex-wrap items-start gap-x-3 gap-y-1 py-2 text-sm">
                            <input type="checkbox" disabled @checked($has) aria-label="{{ $ability->label }}: {{ $has ? 'ticked' : 'not ticked' }}" class="mt-1">
                            <div class="min-w-60 flex-1">
                                <span class="font-semibold">{{ $ability->label }}</span>
                                @unless ($ability->selfService || $ability->objectRule)<x-two-step-lock />@endunless
                                <x-badge :kind="$ability->changes ? 'warn' : 'muted'">{{ $ability->changes ? 'changes' : 'reads' }}</x-badge>
                                @unless ($module['on'])<span class="text-muted">(module switched off)</span>@endunless
                                <p class="text-muted">{{ $ability->description }}</p>
                            </div>
                            @if ($mayChange)
                                @if ($has)
                                    <x-dialog id="untick-{{ $ability->key }}" title="Take away “{{ $ability->label }}”" trigger="Untick" button>
                                        <form method="POST" action="{{ route('core.access-groups.untick', $group->key, false) }}" class="flex flex-col gap-3">
                                            @csrf
                                            <input type="hidden" name="ability" value="{{ $ability->key }}">
                                            <input type="hidden" name="dialog" value="untick-{{ $ability->key }}">
                                            <x-field name="reason" personal-note required maxlength="200" label="Reason" full :returned="old('dialog') === 'untick-'.$ability->key" />
                                            <x-form-actions>
                                                <x-button size="sm">Take away</x-button>
                                                <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                            </x-form-actions>
                                        </form>
                                    </x-dialog>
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
@endsection
