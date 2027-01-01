@extends('layouts.app')
@section('title', $heading)
@section('content')
    <div class="flex max-w-3xl flex-wrap items-center justify-between gap-x-6">
        <x-page-heading>{{ $heading }}</x-page-heading>

        {{-- Whose hours and which period: one form, so a change to either keeps the other. htmx loads the page on a
             change; without scripting the Show button sends it (#381). --}}
        <form method="GET" action="{{ route('wh.my-hours', [], false) }}" class="mb-4 flex flex-wrap items-center gap-2"
            hx-get="{{ route('wh.my-hours', [], false) }}" hx-trigger="change" hx-target="#main" hx-select="#main" hx-swap="outerHTML" hx-push-url="true">
            @if ($caredFor->isNotEmpty())
                {{-- A carer switches between their own hours and those of each person they look after. --}}
                <x-pill-select name="person" label="Whose hours" tone="teal">
                    <option value="" @selected($own)>Me</option>
                    @foreach ($caredFor as $other)
                        <option value="{{ $other->id }}" @selected($other->id === $person->id)>{{ $other->name }}</option>
                    @endforeach
                </x-pill-select>
            @endif
            <x-pill-select name="period" label="Period" tone="orange">
                @foreach ($periods as $choice)
                    <option value="{{ $choice->key() }}" @selected($choice->key() === $period->key())>{{ $choice->label() }}</option>
                @endforeach
            </x-pill-select>
            <noscript><x-button variant="secondary" size="sm">Show</x-button></noscript>
        </form>
    </div>

    {{-- A leaving user reads their own hours and records none. --}}
    @unless ($viewer->isLeavingUser())
        <nav aria-label="Work hours" class="mb-6 grid max-w-3xl grid-cols-2 gap-3 sm:grid-cols-4">
            @canany(['record-own-hours', 'record-for-others'])
                <x-action-tile :href="route('wh.record', [], false)" tone="orange" icon="plus" note="Add hours you did">Record time</x-action-tile>
            @endcanany
            <x-action-tile :href="route('wh.tasks.index', [], false)" tone="teal" icon="list" note="Every group’s tasks">Task lists</x-action-tile>
            <x-action-tile :href="route('wh.board.index', [], false)" tone="amber" icon="board" :note="$jobs">Job board</x-action-tile>
            @if ($own)
                <x-action-tile :href="route('wh.paper.print', [], false).'?person='.$person->id" tone="leaf" icon="printer" note="Print to fill in by hand">Paper sheet</x-action-tile>
            @endif
        </nav>
    @endunless

        <x-workhours::questions :questions="$questions" :back="$thisPage" />

        <x-workhours::billed-changed :billed="$billed" :lots="$billedLots" :totals="false" />

        <x-card tone="leaf" class="max-w-3xl">
            <p class="text-2xl font-bold tabular-nums">@hours($done) of @hours($owed->hours) <span class="text-base font-normal text-muted">hours done</span></p>
            {{-- A native progress bar, drawn with Tailwind only: no style attribute, for the coming CSP (#213). --}}
            <progress value="{{ $percent }}" max="100" aria-label="Hours done" class="my-3 block h-3 w-full appearance-none overflow-hidden rounded-full bg-surface-muted text-progress [&::-moz-progress-bar]:bg-progress-fill [&::-webkit-progress-bar]:bg-surface-muted [&::-webkit-progress-value]:bg-progress-fill">{{ $percent }}%</progress>
            @if ($left > 0)
                <p class="font-semibold">@count($left, 'hour') to go</p>
            @elseif ($owed->hours > 0)
                <p class="font-semibold">Done for this period.</p>
            @else
                <p class="font-semibold">No hours owed this period.</p>
            @endif
            @if ($owed->notes !== [])
                <x-help as="ul" class="mt-3 list-disc pl-5">
                    @foreach ($owed->notes as $note)
                        <li>{{ ucfirst($note->words()) }}</li>
                    @endforeach
                </x-help>
            @endif
        </x-card>

        @if ($households !== [])
            <x-section-heading id="households-heading">My household hours</x-section-heading>
            @if (collect($households)->contains(fn ($household) => $household->people !== null))
                {{-- Say how the total is worked out: the people's lines first, then their household's total under a rule,
                     as on a bill (#381). Where the household shares its hours, Left is not the sum of the people's. --}}
                <x-help class="mb-2 max-w-3xl">
                    A household’s total adds up the hours of the people in it.
                    @if ($sharesHours)
                        Its people share their hours, so one person’s spare hours count towards what another has left.
                    @endif
                </x-help>
            @endif
            <x-table labelledby="households-heading">
                <thead>
                    <tr><th>Household</th><th>Owed</th><th>Done</th><th>Left</th></tr>
                </thead>
                @foreach ($households as $household)
                    <tbody>
                        @foreach ($household->people ?? [] as $member)
                            <tr>
                                <td><span class="inline-block pl-4">{{ $member->name }}</span></td>
                                <td class="whitespace-nowrap tabular-nums">{{ $member->owedHours() }}</td>
                                <td class="whitespace-nowrap tabular-nums">{{ $member->doneHours() }}</td>
                                <td class="whitespace-nowrap tabular-nums">{{ $member->leftHours() }}</td>
                            </tr>
                        @endforeach
                        @if ($household->people === null)
                            <tr>
                                <td>{{ $household->label }} <span class="text-muted">(Lot {{ $household->lotNo }})</span></td>
                                <td class="whitespace-nowrap tabular-nums">{{ $household->owedHours() }}</td>
                                <td class="whitespace-nowrap tabular-nums">{{ $household->doneHours() }}</td>
                                <td class="whitespace-nowrap tabular-nums">{{ $household->leftHours() }}</td>
                            </tr>
                        @else
                            <tr class="font-semibold">
                                <td class="border-t-2 border-heading">{{ $household->label }} <span class="font-normal text-muted">(Lot {{ $household->lotNo }})</span> total</td>
                                <td class="whitespace-nowrap tabular-nums border-t-2 border-heading">{{ $household->owedHours() }}</td>
                                <td class="whitespace-nowrap tabular-nums border-t-2 border-heading">{{ $household->doneHours() }}</td>
                                <td class="whitespace-nowrap tabular-nums border-t-2 border-heading">{{ $household->leftHours() }}</td>
                            </tr>
                        @endif
                    </tbody>
                @endforeach
            </x-table>
        @endif

        <x-section-heading id="entries-heading">{{ $own ? 'My entries' : $person->name.'’s entries' }}</x-section-heading>
        @if ($entries->isEmpty())
            <x-empty>No entries in this period.</x-empty>
        @else
            <x-table labelledby="entries-heading">
                <thead>
                    <tr><th>Date</th><th>Task</th><th>Hours</th><th>Note</th><th>Status</th></tr>
                </thead>
                <tbody>
                    @foreach ($entries as $entry)
                        <tr @class(['text-muted' => $entry->withdrawn_at !== null || $entry->task->isDeclined()])>
                            <td class="whitespace-nowrap">@date($entry->work_date)</td>
                            <x-struck :when="$entry->withdrawn_at !== null">{{ $entry->task->project->group->label() }}: {{ $entry->task->project->name }}: {{ $entry->task->name }}</x-struck>
                            <x-struck :when="$entry->withdrawn_at !== null" class="whitespace-nowrap">@hours($entry->hours)</x-struck>
                            <x-struck :when="$entry->withdrawn_at !== null">{{ $entry->noteBesideTask() }}</x-struck>
                            <td>
                                @if ($entry->withdrawn_at !== null)
                                    <x-badge>Withdrawn</x-badge> {{ $entry->withdrawal_reason }}
                                @elseif ($entry->task->isDeclined())
                                    <x-badge kind="warn">Task declined</x-badge> {{ $entry->task->note }}
                                @elseif (in_array($entry->id, $inQuestion, true))
                                    <x-badge kind="warn">In question</x-badge>
                                @endif
                                @if ($entry->credit_contact_id !== $person->id)
                                    <span class="block">for {{ $entry->creditTo->name }}</span>
                                @endif
                                @if ($entry->paper_sheet_id !== null)
                                    <span class="block">from paper sheet {{ $entry->paperSheet->ref }}</span>
                                @endif
                                @if ($entry->entered_by !== $person->id)
                                    <span class="block">recorded by {{ $enteredBy[$entry->entered_by] ?? 'someone' }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
@endsection
