@extends('layouts.app')
@section('title', $heading)
@section('content')
    <x-page-heading>{{ $heading }}</x-page-heading>

        @php
            $own = $person->id === $viewer->id;
            $whose = $own ? '' : 'person='.$person->id.'&';
            $percent = $owed->hours > 0 ? min(100, (int) round($done / $owed->hours * 100)) : 100;
        @endphp

        @if ($caredFor->isNotEmpty())
            {{-- A carer switches between their own hours and those of each person they look after. --}}
            <nav aria-label="Whose hours" class="mb-4 flex flex-wrap gap-2 text-sm">
                <a href="{{ route('wh.my-hours', [], false) }}" @if ($own) aria-current="page" class="font-semibold" @endif>My hours</a>
                @foreach ($caredFor as $other)
                    <a href="{{ route('wh.my-hours', [], false) }}?person={{ $other->id }}" @if ($other->id === $person->id) aria-current="page" class="font-semibold" @endif>{{ $other->name }}</a>
                @endforeach
            </nav>
        @endif

        <p class="mb-4 flex flex-wrap items-center gap-3 text-sm">
            @if ($previous !== null)<a href="{{ route('wh.my-hours', [], false) }}?{{ $whose }}period={{ $previous->key() }}">&larr; {{ $previous->label() }}</a>@endif
            <b>{{ $period->label() }}</b>
            @if ($next !== null)<a href="{{ route('wh.my-hours', [], false) }}?{{ $whose }}period={{ $next->key() }}">{{ $next->label() }} &rarr;</a>@endif
            {{-- A leaving user reads their own hours and records none. --}}
            @unless ($viewer->isLeavingUser())
                <span class="flex gap-3">
                    <a href="{{ route('wh.record', [], false) }}">Record time</a>
                    <a href="{{ route('wh.tasks.index', [], false) }}">Task lists</a>
                    <a href="{{ route('wh.board.index', [], false) }}">Job board</a>
                    @if ($own)<a href="{{ route('wh.paper.print', [], false) }}?person={{ $person->id }}">Print a paper sheet</a>@endif
                </span>
            @endunless
        </p>

        <x-workhours::billed-changed :billed="$billed" :lots="$billedLots" :totals="false" />

        <x-card tone="leaf" class="max-w-3xl">
            <p class="text-2xl font-bold tabular-nums">@hours($done) of @hours($owed->hours) <span class="text-base font-normal text-bend-soft">hours done</span></p>
            {{-- A native progress bar, drawn with Tailwind only: no style attribute, for the coming CSP (#213). --}}
            <progress value="{{ $percent }}" max="100" aria-label="Hours done" class="my-3 block h-3 w-full appearance-none overflow-hidden rounded-full bg-surface-muted text-bend-leaf [&::-moz-progress-bar]:bg-bend-leaf [&::-webkit-progress-bar]:bg-surface-muted [&::-webkit-progress-value]:bg-bend-leaf">{{ $percent }}%</progress>
            @if ($left > 0)
                <p class="font-semibold">{{ \Modules\Core\Pages\Format::count($left, 'hour') }} to go</p>
            @elseif ($owed->hours > 0)
                <p class="font-semibold">Done for this period.</p>
            @else
                <p class="font-semibold">No hours owed this period.</p>
            @endif
            @if ($owed->notes !== [])
                <ul class="mt-3 list-disc pl-5 text-sm text-bend-soft">
                    @foreach ($owed->notes as $note)
                        <li>{{ ucfirst(\Modules\WorkHours\Obligations\ObligationWords::note($note)) }}</li>
                    @endforeach
                </ul>
            @endif
        </x-card>

        @if ($jobs !== null)
            <x-flash>{{ \Modules\Core\Pages\Format::count($jobs['count'], 'job') }} on the job board{{ $jobs['hours'] > 0 ? ', about '.\Modules\Core\Pages\Format::count($jobs['hours'], 'hour') : '' }}. Have a look if any suit you. <a href="{{ route('wh.board.index', [], false) }}">Open the job board</a></x-flash>
        @endif

        @if ($households !== [])
            <x-section-heading id="households-heading">Households</x-section-heading>
            <x-table labelledby="households-heading">
                <thead>
                    <tr><th>Household</th><th>Owed</th><th>Done</th><th>Left</th></tr>
                </thead>
                <tbody>
                    @foreach ($households as $household)
                        <tr>
                            <td>{{ $household->label }} <span class="text-bend-soft">(Lot {{ $household->lotNo }})</span></td>
                            <td class="whitespace-nowrap tabular-nums">{{ $household->owedHours() }}</td>
                            <td class="whitespace-nowrap tabular-nums">{{ $household->doneHours() }}</td>
                            <td class="whitespace-nowrap tabular-nums">{{ $household->leftHours() }}</td>
                        </tr>
                        @foreach ($household->people ?? [] as $member)
                            <tr class="text-bend-soft">
                                <td class="pl-8">{{ $member->name }}</td>
                                <td class="whitespace-nowrap tabular-nums">{{ $member->owedHours() }}</td>
                                <td class="whitespace-nowrap tabular-nums">{{ $member->doneHours() }}</td>
                                <td class="whitespace-nowrap tabular-nums">{{ $member->leftHours() }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </x-table>
        @endif

        <x-section-heading id="entries-heading">Entries this period</x-section-heading>
        @if ($entries->isEmpty())
            <x-empty>No entries in this period.</x-empty>
        @else
            <x-table labelledby="entries-heading">
                <thead>
                    <tr><th>Date</th><th>Task</th><th>Hours</th><th>Note</th><th>Status</th></tr>
                </thead>
                <tbody>
                    @foreach ($entries as $entry)
                        @php($declined = $entry->task->status === \Modules\WorkHours\Tasks\TaskStatus::Declined)
                        <tr @class(['text-bend-soft' => $entry->withdrawn_at !== null || $declined])>
                            <td class="whitespace-nowrap">@date($entry->work_date)</td>
                            <td @class(['line-through' => $entry->withdrawn_at !== null])>{{ $entry->task->project->group->label() }}: {{ $entry->task->project->name }}: {{ $entry->task->name }}</td>
                            <td @class(['whitespace-nowrap', 'line-through' => $entry->withdrawn_at !== null])>@hours($entry->hours)</td>
                            <td @class(['line-through' => $entry->withdrawn_at !== null])>{{ $entry->note }}</td>
                            <td>
                                @if ($entry->withdrawn_at !== null)
                                    <x-badge>Withdrawn</x-badge> {{ $entry->withdrawal_reason }}
                                @elseif ($declined)
                                    <x-badge kind="warn">Task declined</x-badge> {{ $entry->task->note }}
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
