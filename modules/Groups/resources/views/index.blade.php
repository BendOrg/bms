@extends('layouts.app')
@section('title', 'Community groups')
@section('content')
    <x-page-heading>Community groups</x-page-heading>
    <x-help class="mb-4 max-w-3xl">The Coordination Committee, its focus groups and their teams, with the people to ask in each. @if ($join !== null) Ask to join any focus group or team here: a convenor of the group answers, and you get an email when they do. Leaving is on My details.@endif @if ($canManage) Here you add a group, rename it and withdraw it; a group's page gives its roles.@endif</x-help>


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

    @if (! $hasGroups)
        <x-empty class="mb-6">No groups yet.</x-empty>
    @else
        {{-- One card per head, folded: its teams roll down inside (#417). --}}
        <p class="mb-3 print:hidden"><x-button type="button" variant="secondary" size="sm" data-sections-toggle>Open all</x-button></p>
        <section aria-label="Community groups" class="mb-6 flex flex-col gap-3">
            @foreach ($cards as $card)
                <x-fold-card data-section>
                    <x-slot:summary>
                        <span class="flex flex-1 flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                            <span class="text-lg font-semibold">{{ $card['head']->name }}</span>
                            <span class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                                <span class="text-muted">{{ $card['teams']->isEmpty() ? 'no teams' : trans_choice(':count team|:count teams', $card['teams']->count()) }}</span>
                                @if ($counts !== null)<span class="text-muted tabular-nums">{{ trans_choice(':count member|:count members', $counts[$card['head']->id] ?? 0) }}</span>@endif
                                @if (! $card['head']->isCommittee() && ($holders[$card['head']->id] ?? collect())->isEmpty())<x-badge kind="warn">no convenor</x-badge>@endif
                                @if ($card['teamsWithoutConvenor'] > 0)<x-badge kind="warn">{{ trans_choice(':count team without a convenor|:count teams without a convenor', $card['teamsWithoutConvenor']) }}</x-badge>@endif
                            </span>
                        </span>
                    </x-slot:summary>
                    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm">@include('groups::partials.holders', ['group' => $card['head']])</p>
                        <div class="flex flex-wrap items-center gap-2 text-sm">
                            {{-- The committee is joined by holding a seat on it, so it is not asked for. --}}
                            @if ($join !== null && ! $card['head']->isCommittee())@include('groups::partials.join', ['group' => $card['head']])@endif
                            <x-button variant="secondary" size="sm" :href="route('groups.show', $card['head']->id, false)">Open the group</x-button>
                        </div>
                    </div>
                    @if ($card['teams']->isNotEmpty())
                        <x-table :label="'Teams of '.$card['head']->name">
                            <thead><tr><th>Team</th>@if ($counts !== null)<th>Members</th>@endif<th>Convenors and representatives</th>@if ($join !== null)<th>Join</th>@endif</tr></thead>
                            <tbody>
                                @foreach ($card['teams'] as $team)
                                    <tr>
                                        <td><a href="{{ route('groups.show', $team->id, false) }}">{{ $team->name }}</a></td>
                                        @if ($counts !== null)<td class="tabular-nums">{{ $counts[$team->id] ?? 0 }}</td>@endif
                                        <td>@include('groups::partials.holders', ['group' => $team])</td>
                                        @if ($join !== null)<td>@include('groups::partials.join', ['group' => $team])</td>@endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </x-table>
                    @endif
                </x-fold-card>
            @endforeach
        </section>

        @if ($others->isNotEmpty())
            <x-table class="mb-6" label="Other groups">
                <thead><tr><th>Group</th><th>Kind</th>@if ($counts !== null)<th>Members</th>@endif<th>Convenors and representatives</th></tr></thead>
                <tbody>
                    @foreach ($others as $group)
                        <tr>
                            <td><a href="{{ route('groups.show', $group->id, false) }}">{{ $group->label() }}</a></td>
                            <td>{{ $group->kindLabel() }}</td>
                            @if ($counts !== null)<td class="tabular-nums">{{ $counts[$group->id] ?? 0 }}</td>@endif
                            <td>@include('groups::partials.holders', ['group' => $group])</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    @endif
@endsection
