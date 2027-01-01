@extends('layouts.app')
@section('title', 'Job board')
@section('content')
    <x-page-heading>Job board</x-page-heading>

    <x-help class="mb-4 max-w-3xl">Jobs the groups would like done, each by one person. Take one and record your hours on it as you go. When it's done, tick “Job completed”. Can't finish it? Give it back, and somebody else can take it.</x-help>

    @includeWhen($canPost || $taken->isNotEmpty() || $done->total() > 0, 'workhours::board._mine')

    <x-section-heading id="open-jobs-heading">Open jobs</x-section-heading>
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
    @if ($open->isEmpty())
        <x-empty>No open jobs right now.</x-empty>
    @else
        {{-- On a phone the other columns move under the job's name, so its buttons are in view without sliding (#479). --}}
        <x-table labelledby="open-jobs-heading">
            <thead>
                <tr><th class="max-sm:hidden">Group</th><th>Job</th><th class="max-sm:hidden">Estimate</th><th class="max-sm:hidden">Needed by</th>@if ($canPost || $withdrawable->isNotEmpty())<th></th>@endif</tr>
            </thead>
            <tbody>
                @foreach ($open as $job)
                    <tr id="job-{{ $job->id }}">
                        <td class="max-sm:hidden">{{ $job->task->project->group->label() }}<x-help as="span" class="block">{{ $job->task->project->name }}</x-help></td>
                        <td>
                            <b>{{ $job->task->name }}</b>
                            @if ($job->details !== null)<x-help as="span" class="block">{{ $job->details }}</x-help>@endif
                            <span class="mt-1 block sm:hidden">
                                <span class="block">{{ $job->task->project->group->label() }}: {{ $job->task->project->name }}</span>
                                @if ($job->est_hours !== null)<span class="block">About @hours($job->est_hours) hours</span>@endif
                                @if ($job->hoursDone()->toFloat() > 0)<span class="block">@hours($job->hoursDone()->toFloat()) hours done so far</span>@endif
                                @if ($job->needed_by !== null)<span class="block">Needed by @date($job->needed_by)</span>@endif
                            </span>
                        </td>
                        <td class="whitespace-nowrap max-sm:hidden">@if ($job->est_hours !== null)@hours($job->est_hours) hours @endif @if ($job->hoursDone()->toFloat() > 0)<x-help as="span" class="block">@hours($job->hoursDone()->toFloat()) done so far</x-help>@endif</td>
                        <td class="whitespace-nowrap max-sm:hidden">@date($job->needed_by)</td>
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
