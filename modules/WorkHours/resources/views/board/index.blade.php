@extends('layouts.app')
@section('title', 'Job board')
@section('content')
    <x-page-heading>Job board</x-page-heading>

    <x-help class="mb-4 max-w-3xl">Jobs the groups would like done. Take one, do it, then claim it with the date you finished and the total hours: the hours count at once, and the group checks the job afterwards. <a href="{{ route('wh.board.mine', [], false) }}" class="font-semibold">My jobs</a></x-help>

    @if ($canPost && $groups->isNotEmpty())
        <div class="mb-4 flex flex-wrap gap-2">
            <x-dialog id="post-job" title="Post a job" trigger="Post a job" button>
                <form method="POST" action="{{ route('wh.board.store', [], false) }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="dialog" value="post-job">
                    <x-field type="select" name="where" label="Group, and project if you know it" required full data-picker="Group|Team|Project" :returned="old('dialog') === 'post-job'">
                        @foreach ($groups as $group)
                            <optgroup label="{{ $group->label() }}">
                                <option value="group:{{ $group->id }}" data-steps="{{ $steps['group:'.$group->id] }}" @selected(old('dialog') === 'post-job' && old('where') === 'group:'.$group->id)>{{ $group->label() }}: General jobs</option>
                                @foreach ($projects->get($group->id, collect())->where('name', '!=', $generalProject) as $project)
                                    <option value="project:{{ $project->id }}" data-steps="{{ $steps['project:'.$project->id] }}" @selected(old('dialog') === 'post-job' && old('where') === 'project:'.$project->id)>{{ $group->label() }}: {{ $project->name }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </x-field>
                    <x-field name="what" label="The job" required maxlength="160" full :returned="old('dialog') === 'post-job'" />
                    <x-field type="textarea" name="details" personal-note label="Details (optional)" maxlength="1000" rows="3" full :returned="old('dialog') === 'post-job'"></x-field>
                    <div class="flex flex-wrap gap-3">
                        <x-field type="number" name="est_hours" label="Estimated hours (optional)" step="0.25" min="0.25" full wrapper="flex-1" :returned="old('dialog') === 'post-job'" />
                        <x-field type="date" name="needed_by" label="Needed by (optional)" min="{{ $today->toDateString() }}" full wrapper="flex-1" :returned="old('dialog') === 'post-job'" />
                    </div>
                    <x-form-actions>
                        <x-button size="sm">Post the job</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
        </div>
    @endif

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
                            @if ($job->details !== null)<x-help as="span" class="block">{{ $job->details }}</x-help>@endif
                        </td>
                        <td class="text-sm">
                            {{ $job->taker?->name }}:
                            @hours($job->claimEntry?->hours) hours @if ($job->est_hours !== null)(estimated @hours($job->est_hours))@endif @if ($job->overEstimate()) <x-badge kind="warn">Over estimate</x-badge> <span class="text-muted">(more hours claimed than estimated)</span>@endif,
                            finished @date($job->claimEntry?->work_date)
                            @if ($job->claimEntry?->note !== null)<span class="block">{{ $job->claimEntry->note }}</span>@endif
                            @if ($job->claim_photo_path !== null)<x-photo class="mt-1" id="job-photo-{{ $job->id }}" :src="route('wh.files.show', ['kind' => 'board-photo', 'id' => $job->id], false)" alt="Photo of {{ $job->task->name }}" :viewable="! str_ends_with(strtolower($job->claim_photo_path), '.heic')" />@endif
                        </td>
                        <td>
                            <div class="flex flex-col gap-2">
                                <form method="POST" action="{{ route('wh.board.done', $job->id, false) }}">
                                    @csrf
                                    <x-button size="sm">Done</x-button>
                                </form>
                                <x-dialog id="not-finished-{{ $job->id }}" title="Not finished yet: {{ $job->task->name }}" trigger="Not finished yet" button>
                                    <form method="POST" action="{{ route('wh.board.not-finished', $job->id, false) }}" class="flex flex-col gap-3">
                                        @csrf
                                        <input type="hidden" name="dialog" value="not-finished-{{ $job->id }}">
                                        <x-field name="note" personal-note label="What is still to do" required maxlength="255" full :returned="old('dialog') === 'not-finished-'.$job->id" />
                                        <x-form-actions>
                                            <x-button size="sm">Send it back</x-button>
                                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                        </x-form-actions>
                                    </form>
                                </x-dialog>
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
                        <td>{{ $job->task->project->group->label() }}<x-help as="span" class="block">{{ $job->task->project->name }}</x-help></td>
                        <td>
                            <b>{{ $job->task->name }}</b>
                            @if ($job->details !== null)<x-help as="span" class="block">{{ $job->details }}</x-help>@endif
                        </td>
                        <td class="whitespace-nowrap">@if ($job->est_hours !== null)@hours($job->est_hours) hours @endif</td>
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
                                        <x-dialog id="withdraw-job-{{ $job->id }}" title="Withdraw the job “{{ $job->task->name }}”" trigger="Withdraw" button>
                                            <form method="POST" action="{{ route('wh.board.withdraw', $job->id, false) }}" class="flex flex-col gap-3">
                                                @csrf
                                                <input type="hidden" name="dialog" value="withdraw-job-{{ $job->id }}">
                                                <x-field name="reason" personal-note required maxlength="255" label="Why it is withdrawn" full :returned="old('dialog') === 'withdraw-job-'.$job->id" />
                                                <x-form-actions>
                                                    <x-button size="sm">Withdraw</x-button>
                                                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                                </x-form-actions>
                                            </form>
                                        </x-dialog>
                                    @endif
                                </div>
                            </td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
