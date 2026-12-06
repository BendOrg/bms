@extends('layouts.app')
@section('title', 'Job board')
@section('content')
    @php($number = fn (?float $value) => $value === null ? '' : \Modules\WorkHours\Entries\RecordEntry::number($value))
    <x-page-heading>Job board</x-page-heading>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash warn>{{ $errors->first() }}</x-flash>
    @endif

    <p class="mb-4 max-w-3xl text-sm text-bend-soft">Jobs the groups would like done. Take one, do it, then claim it with the date you finished and the total hours: the hours count at once, and the group checks the job afterwards. <a href="/work-hours/board/mine" class="font-semibold text-bend-teal underline">My jobs</a></p>

    @if ($toCheck->isNotEmpty())
        <x-section-heading tone="amber">To check</x-section-heading>
        <p class="mb-2 text-sm text-bend-soft">These jobs are claimed and the hours count already. Mark a job done, or say it is not finished yet with a note: that takes the hours back off and gives the job back to the person who took it.</p>
        <x-table>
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
                            {{ $job->taker?->name() }}:
                            {{ $number($job->claimEntry?->hours) }} hours{{ $job->est_hours !== null ? ' (estimated '.$number($job->est_hours).')' : '' }}@if ($job->overEstimate()) <x-badge kind="warn" title="More hours were claimed than the job was estimated to take">Over estimate</x-badge>@endif,
                            finished {{ $job->claimEntry?->work_date->format('j M Y') }}
                            @if ($job->claimEntry?->note !== null)<span class="block">{{ $job->claimEntry->note }}</span>@endif
                            @if ($job->claim_photo_path !== null)<a class="block" href="/work-hours/files/board-photo/{{ $job->id }}">Photo</a>@endif
                        </td>
                        <td>
                            <div class="flex flex-col gap-2">
                                <form method="POST" action="/work-hours/board/{{ $job->id }}/done">
                                    @csrf
                                    <x-button size="sm">Done</x-button>
                                </form>
                                <form method="POST" action="/work-hours/board/{{ $job->id }}/not-finished" class="flex flex-wrap items-end gap-2">
                                    @csrf
                                    <x-input name="note" label="What is still to do" required maxlength="255" />
                                    <x-button variant="secondary" size="sm">Not finished yet</x-button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif

    <x-section-heading>Open jobs</x-section-heading>
    @if ($open->isEmpty())
        <p class="text-sm text-bend-soft">No open jobs right now.</p>
    @else
        <x-table>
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
                        <td class="whitespace-nowrap">{{ $job->est_hours !== null ? $number($job->est_hours).' hours' : '' }}</td>
                        <td class="whitespace-nowrap">{{ $job->needed_by?->format('j M Y') }}</td>
                        @if ($canPost || $withdrawable->isNotEmpty())
                            <td>
                                <div class="flex flex-col gap-2">
                                    @if ($canPost)
                                        <form method="POST" action="/work-hours/board/{{ $job->id }}/take">
                                            @csrf
                                            <x-button size="sm">Take it</x-button>
                                        </form>
                                    @endif
                                    @if ($withdrawable->contains($job->id))
                                        <form method="POST" action="/work-hours/board/{{ $job->id }}/withdraw" class="flex flex-wrap items-end gap-1">
                                            @csrf
                                            <x-input name="reason" required maxlength="255" placeholder="Why it is withdrawn" aria-label="Why withdraw the job {{ $job->task->name }}" />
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
            <form method="POST" action="/work-hours/board" class="flex flex-col gap-3">
                @csrf
                <x-input type="select" name="where" label="Group, and project if you know it" required :error="$errors->first('where')">
                    @foreach ($groups as $group)
                        <optgroup label="{{ $group->label() }}">
                            <option value="group:{{ $group->id }}" @selected(old('where') === 'group:'.$group->id)>{{ $group->label() }}: General jobs</option>
                            @foreach ($projects->get($group->id, collect())->where('name', '!=', \Modules\WorkHours\Board\BoardJobs::GENERAL) as $project)
                                <option value="project:{{ $project->id }}" @selected(old('where') === 'project:'.$project->id)>{{ $group->label() }}: {{ $project->name }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </x-input>
                <x-input name="what" label="The job" required maxlength="160" :value="old('what')" :error="$errors->first('what')" full />
                <x-input type="textarea" name="details" label="Details (optional)" maxlength="1000" rows="3" :error="$errors->first('details')" full>{{ old('details') }}</x-input>
                <div class="flex flex-wrap gap-3">
                    <x-input type="number" name="est_hours" label="Estimated hours (optional)" step="0.25" min="0.25" :value="old('est_hours')" :error="$errors->first('est_hours')" />
                    <x-input type="date" name="needed_by" label="Needed by (optional)" min="{{ $today->toDateString() }}" :value="old('needed_by')" :error="$errors->first('needed_by')" />
                </div>
                <div><x-button>Post the job</x-button></div>
            </form>
        </x-card>
    @endif
@endsection
