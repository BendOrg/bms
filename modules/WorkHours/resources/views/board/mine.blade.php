@extends('layouts.app')
@section('title', 'My jobs')
@section('content')
    <x-page-heading>My jobs</x-page-heading>

    <x-help class="mb-4 max-w-3xl">The jobs you took from the <a href="{{ route('wh.board.index', [], false) }}" class="font-semibold">job board</a>. When a job is done, claim it with the date you finished and the total hours.</x-help>

    @forelse ($jobs as $job)
        <x-card class="mb-4 max-w-3xl" padding="sm" :tone="$job->isDone() ? 'leaf' : 'teal'" id="job-{{ $job->id }}">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <x-card-title>{{ $job->task->name }}</x-card-title>
                @if ($job->isTaken())
                    <x-badge>Taken</x-badge>
                @else
                    <x-badge kind="signed">Done</x-badge>
                @endif
            </div>
            <x-help>
                {{ $job->task->project->group->label() }}: {{ $job->task->project->name }}
                @if ($job->est_hours !== null) · estimated @hours($job->est_hours) hours @endif
                @if ($job->needed_by !== null) · needed by @date($job->needed_by) @endif
            </x-help>
            @if ($job->details !== null)<p class="mt-1 text-sm">{{ $job->details }}</p>@endif

            @if ($job->isTaken())
                @if ($job->check_note !== null)
                    <x-flash warn>The claim was taken back: {{ $job->check_note }}</x-flash>
                @endif
                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <x-dialog id="claim-job-{{ $job->id }}" title="Claim the job “{{ $job->task->name }}”" trigger="Claim the job" button>
                        <form method="POST" action="{{ route('wh.board.claim', $job->id, false) }}" data-submit-once enctype="multipart/form-data" class="flex flex-col gap-3">
                            @csrf
                            <input type="hidden" name="dialog" value="claim-job-{{ $job->id }}">
                            <x-field type="date" name="work_date" label="Date finished" required min="{{ $earliest->toDateString() }}" max="{{ $today->toDateString() }}" :value="$today->toDateString()" full :returned="old('dialog') === 'claim-job-'.$job->id" />
                            <x-field type="number" name="hours" label="Total hours" required step="0.01" min="0.01" full :returned="old('dialog') === 'claim-job-'.$job->id" />
                            <x-field name="note" personal-note label="Note (optional)" maxlength="255" full :returned="old('dialog') === 'claim-job-'.$job->id" />
                            <x-field type="file" name="photo" label="Photo (optional, up to 5 MB)" accept="image/jpeg,image/png,image/webp,image/heic" full :returned="old('dialog') === 'claim-job-'.$job->id" />
                            <x-form-actions>
                                <x-button size="sm">Claim the job</x-button>
                                <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                            </x-form-actions>
                        </form>
                        <x-help class="mt-2">{{ $claimLimit }}</x-help>
                    </x-dialog>
                    <form method="POST" action="{{ route('wh.board.give-back', $job->id, false) }}">
                        @csrf
                        <x-button variant="secondary" size="sm">Give it back</x-button>
                    </form>
                </div>
            @elseif ($job->claimEntry !== null)
                <p class="mt-2 text-sm">Claimed @hours($job->claimEntry->hours) hours, finished @date($job->claimEntry->work_date). @if ($job->overEstimate()) <x-badge kind="warn">Over estimate</x-badge> <span class="text-muted">(more hours claimed than estimated)</span>@endif</p>
                @if ($job->claim_photo_path !== null)<x-photo class="mt-1" id="job-photo-{{ $job->id }}" :src="route('wh.files.show', ['kind' => 'board-photo', 'id' => $job->id], false)" alt="Photo of {{ $job->task->name }}" :viewable="! str_ends_with(strtolower($job->claim_photo_path), '.heic')" />@endif
                @can('withdraw-entry', $job->claimEntry)
                    <div class="mt-2"><x-workhours::take-back-claim :entry="$job->claimEntry" /></div>
                @endcan
            @endif
        </x-card>
    @empty
        <x-help>You have not taken any jobs. Have a look at the <a href="{{ route('wh.board.index', [], false) }}">job board</a>.</x-help>
    @endforelse
    <div class="mt-4 max-w-3xl">{{ $jobs->links() }}</div>
@endsection
