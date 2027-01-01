{{-- One of the viewer's own jobs on the Job board: taken, with its hours so far, or done. Needs $job, its task read with BoardLists::withHours(). --}}
<x-card class="mb-4 max-w-3xl" padding="sm" :tone="$job->isDone() ? 'leaf' : 'teal'" id="job-{{ $job->id }}">
    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
        <x-card-title level="3">{{ $job->task->name }}</x-card-title>
        @if ($job->isTaken())
            <x-badge>Taken</x-badge>
        @else
            <x-badge kind="signed">Completed</x-badge>
        @endif
    </div>
    <x-help>
        {{ $job->task->project->group->label() }}: {{ $job->task->project->name }}
        @if ($job->needed_by !== null) · needed by @date($job->needed_by) @endif
    </x-help>
    @if ($job->details !== null)<p class="mt-1 text-sm">{{ $job->details }}</p>@endif
    <p class="mt-2 text-sm">
        <b class="tabular-nums">@hours($job->hoursDone()->toFloat())@if ($job->est_hours !== null) of @hours($job->est_hours)@endif hours</b>@if ($job->finished_on !== null), finished on @date($job->finished_on)@else recorded so far @endif
        @if ($job->overEstimate()) <x-badge kind="warn">Over estimate</x-badge>@endif
    </p>

    @if ($job->isTaken())
        <div class="mt-3 flex flex-wrap items-center gap-2">
            <x-button size="sm" :href="route('wh.record', ['task' => $job->task_id], false)">Record hours<span class="sr-only"> on {{ $job->task->name }}</span></x-button>
            <x-dialog id="complete-job-{{ $job->id }}" title="Is “{{ $job->task->name }}” completed?" trigger="Mark as completed" button>
                <form method="POST" action="{{ route('wh.board.complete', $job->id, false) }}" data-submit-once enctype="multipart/form-data" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="dialog" value="complete-job-{{ $job->id }}">
                    <p>The job leaves the board and takes no more hours. It counts as finished on the last day with hours on it{{ $job->hoursDone()->toFloat() > 0 ? '.' : ', or today, as it has none yet.' }}</p>
                    <x-field type="file" name="photo" label="Photo (optional, up to 5 MB)" accept="image/jpeg,image/png,image/webp,image/heic" full :returned="old('dialog') === 'complete-job-'.$job->id" />
                    <x-form-actions>
                        <x-button size="sm">Mark as completed</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
            <form method="POST" action="{{ route('wh.board.give-back', $job->id, false) }}">
                @csrf
                <x-button variant="secondary" size="sm">Give it back</x-button>
            </form>
        </div>
    @else
        @if ($job->claim_photo_path !== null)<x-photo class="mt-1" id="job-photo-{{ $job->id }}" :src="route('wh.files.show', ['kind' => 'board-photo', 'id' => $job->id], false)" alt="Photo of {{ $job->task->name }}" :viewable="! str_ends_with(strtolower($job->claim_photo_path), '.heic')" />@endif
        @can('reopen-wh-job', $job)
            <div class="mt-2">
                <x-dialog id="reopen-job-{{ $job->id }}" title="Reopen “{{ $job->task->name }}”?" trigger="Reopen" button>
                    <form method="POST" action="{{ route('wh.board.reopen', $job->id, false) }}" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="reopen-job-{{ $job->id }}">
                        <p>Not finished after all? The job is yours again, and you can record more hours on it. Its hours stay{{ $job->claim_photo_path !== null ? ', but its photo is removed' : '' }}.</p>
                        <x-form-actions>
                            <x-button size="sm">Reopen the job</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </x-form-actions>
                    </form>
                </x-dialog>
            </div>
        @endcan
    @endif
</x-card>
