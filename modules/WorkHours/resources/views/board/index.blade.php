@extends('layouts.app')
@section('title', 'Job board')
@section('content')
    <x-page-heading>Job board</x-page-heading>

    <x-help class="mb-4 max-w-3xl">Jobs the groups would like done. Take one, do it, then claim it with the date you finished and the total hours: the hours count at once, and the group checks the job afterwards. <a href="{{ route('wh.board.mine', [], false) }}" class="font-semibold">My jobs</a></x-help>

    @if ($toCheck->isNotEmpty())
        <x-section-heading tone="amber" id="to-check-heading">To check</x-section-heading>
        <x-help class="mb-2">These jobs are claimed and the hours count already. Mark a job done, or say it is not finished yet with a note: that takes the hours back off and gives the job back to the person who took it.</x-help>
        <x-table labelledby="to-check-heading">
            <thead>
                <tr><th>Group</th><th>Job</th><th>Claimed</th><th>Check</th></tr>
            </thead>
            <tbody>
                @foreach ($toCheck as $job)
                    <tr id="job-{{ $job->id }}">
                        <td>{{ $job->task->project->group->label() }}</td>
                        <td>
                            <b>{{ $job->task->name }}</b>
                            @if ($job->details !== null)<span class="block text-sm text-bend-soft">{{ $job->details }}</span>@endif
                        </td>
                        <td class="text-sm">
                            {{ $job->taker?->name }}:
                            @hours($job->claimEntry?->hours) hours{{ $job->est_hours !== null ? ' (estimated '.\Modules\Core\Pages\Format::hours($job->est_hours).')' : '' }}@if ($job->overEstimate()) <x-badge kind="warn">Over estimate</x-badge> <span class="text-muted">(more hours claimed than estimated)</span>@endif,
                            finished @date($job->claimEntry?->work_date)
                            @if ($job->claimEntry?->note !== null)<span class="block">{{ $job->claimEntry->note }}</span>@endif
                            @if ($job->claim_photo_path !== null)<a class="block" href="{{ route('wh.files.show', ['kind' => 'board-photo', 'id' => $job->id], false) }}">Photo</a>@endif
                        </td>
                        <td>
                            <div class="flex flex-col gap-2">
                                <form method="POST" action="{{ route('wh.board.done', $job->id, false) }}">
                                    @csrf
                                    <x-button size="sm">Done</x-button>
                                </form>
                                <form method="POST" action="{{ route('wh.board.not-finished', $job->id, false) }}" class="flex flex-wrap items-end gap-2">
                                    @csrf
                                    {{-- :error="null": Several forms on this page send this field, one for each row: a refused one's error shows at the top of the page, not in every row (#215). --}}
                                    <x-field name="note" personal-note label="What is still to do" required maxlength="255" :error="null" :old="false" />
                                    <x-button variant="secondary" size="sm">Not finished yet</x-button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif

    <x-section-heading id="open-jobs-heading">Open jobs</x-section-heading>
    @if ($open->isEmpty())
        <x-empty>No open jobs right now.</x-empty>
    @else
        <x-table labelledby="open-jobs-heading">
            <thead>
                <tr><th>Group</th><th>Job</th><th>Estimate</th><th>Needed by</th>@if ($canPost || $withdrawable->isNotEmpty())<th></th>@endif</tr>
            </thead>
            <tbody>
                @foreach ($open as $job)
                    <tr id="job-{{ $job->id }}">
                        <td>{{ $job->task->project->group->label() }}<span class="block text-sm text-bend-soft">{{ $job->task->project->name }}</span></td>
                        <td>
                            <b>{{ $job->task->name }}</b>
                            @if ($job->details !== null)<span class="block text-sm text-bend-soft">{{ $job->details }}</span>@endif
                        </td>
                        <td class="whitespace-nowrap">{{ $job->est_hours !== null ? \Modules\Core\Pages\Format::hours($job->est_hours).' hours' : '' }}</td>
                        <td class="whitespace-nowrap">@date($job->needed_by)</td>
                        @if ($canPost || $withdrawable->isNotEmpty())
                            <td>
                                <div class="flex flex-col gap-2">
                                    @if ($canPost)
                                        <form method="POST" action="{{ route('wh.board.take', $job->id, false) }}">
                                            @csrf
                                            <x-button size="sm">Take it</x-button>
                                        </form>
                                    @endif
                                    @if ($withdrawable->contains($job->id))
                                        <form method="POST" action="{{ route('wh.board.withdraw', $job->id, false) }}" class="flex flex-wrap items-end gap-1">
                                            @csrf
                                            <x-field name="reason" personal-note required maxlength="255" label="Why it is withdrawn" aria-label="Why it is withdrawn: the job {{ $job->task->name }}" :error="null" :old="false" />
                                            <x-button variant="secondary" size="sm">Withdraw</x-button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif

    @if ($canPost && $groups->isNotEmpty())
        <x-section-heading>Post a job</x-section-heading>
        <x-card tone="leaf" class="max-w-3xl">
            <form method="POST" action="{{ route('wh.board.store', [], false) }}" class="flex flex-col gap-3">
                @csrf
                <x-field type="select" name="where" label="Group, and project if you know it" required>
                    @foreach ($groups as $group)
                        <optgroup label="{{ $group->label() }}">
                            <option value="group:{{ $group->id }}" @selected(old('where') === 'group:'.$group->id)>{{ $group->label() }}: General jobs</option>
                            @foreach ($projects->get($group->id, collect())->where('name', '!=', \Modules\WorkHours\Board\BoardJobs::GENERAL) as $project)
                                <option value="project:{{ $project->id }}" @selected(old('where') === 'project:'.$project->id)>{{ $group->label() }}: {{ $project->name }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </x-field>
                <x-field name="what" label="The job" required maxlength="160" full />
                <x-field type="textarea" name="details" personal-note label="Details (optional)" maxlength="1000" rows="3" full></x-field>
                <div class="flex flex-wrap gap-3">
                    <x-field type="number" name="est_hours" label="Estimated hours (optional)" step="0.25" min="0.25" />
                    <x-field type="date" name="needed_by" label="Needed by (optional)" min="{{ $today->toDateString() }}" />
                </div>
                <div><x-button>Post the job</x-button></div>
            </form>
        </x-card>
    @endif
@endsection
