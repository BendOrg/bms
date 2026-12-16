@extends('layouts.app')
@section('title', 'My jobs')
@section('content')
    <x-page-heading>My jobs</x-page-heading>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash kind="error">{{ $errors->first() }}</x-flash>
    @endif

    <p class="mb-4 max-w-3xl text-sm text-bend-soft">The jobs you took from the <a href="{{ route('wh.board.index', [], false) }}" class="font-semibold">job board</a>. When a job is done, claim it with the date you finished and the total hours.</p>

    @forelse ($jobs as $job)
        <x-card class="mb-4 max-w-3xl" padding="sm" :tone="$job->state === \Modules\WorkHours\Board\JobState::Done ? 'leaf' : 'teal'" id="job-{{ $job->id }}">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-lg font-semibold text-bend-teal-dark">{{ $job->task->name }}</h2>
                @if ($job->state === \Modules\WorkHours\Board\JobState::Taken)
                    <x-badge>Taken</x-badge>
                @elseif ($job->state === \Modules\WorkHours\Board\JobState::Claimed)
                    <x-badge kind="warn">Claimed, waiting to be checked</x-badge>
                @else
                    <x-badge kind="signed">Done</x-badge>
                @endif
            </div>
            <p class="text-sm text-bend-soft">
                {{ $job->task->project->group->label() }}: {{ $job->task->project->name }}
                @if ($job->est_hours !== null) · estimated @hours($job->est_hours) hours @endif
                @if ($job->needed_by !== null) · needed by @date($job->needed_by) @endif
            </p>
            @if ($job->details !== null)<p class="mt-1 text-sm">{{ $job->details }}</p>@endif

            @if ($job->state === \Modules\WorkHours\Board\JobState::Taken)
                @if ($job->check_note !== null)
                    <x-flash warn>Not finished yet: {{ $job->check_note }}</x-flash>
                @endif
                <form method="POST" action="{{ route('wh.board.claim', $job->id, false) }}" data-submit-once enctype="multipart/form-data" class="mt-3 flex flex-wrap items-end gap-3">
                    @csrf
                    <x-field type="date" name="work_date" label="Date finished" required min="{{ $earliest->toDateString() }}" max="{{ $today->toDateString() }}" :value="$today->toDateString()" :error="null" />
                    <x-field type="number" name="hours" label="Total hours" required step="0.01" min="0.01" :error="null" :old="false" />
                    <x-field name="note" personal-note label="Note (optional)" maxlength="255" :error="null" :old="false" />
                    <x-field type="file" name="photo" label="Photo (optional, up to 5 MB)" accept="image/jpeg,image/png,image/webp,image/heic" :error="null" />
                    <x-button>Claim the job</x-button>
                </form>
                <p class="mt-1 text-sm text-bend-soft">{{ $claimLimit }}</p>
                <form method="POST" action="{{ route('wh.board.give-back', $job->id, false) }}" class="mt-2">
                    @csrf
                    <x-button variant="secondary" size="sm">Give it back</x-button>
                </form>
            @elseif ($job->claimEntry !== null)
                <p class="mt-2 text-sm">Claimed @hours($job->claimEntry->hours) hours @if ($job->overEstimate()) <x-badge kind="warn">Over estimate</x-badge> <span class="text-bend-soft">(more hours claimed than estimated)</span> @endif, finished @date($job->claimEntry->work_date). The hours count already.</p>
            @endif
        </x-card>
    @empty
        <p class="text-sm text-bend-soft">You have not taken any jobs. Have a look at the <a href="{{ route('wh.board.index', [], false) }}">job board</a>.</p>
    @endforelse
    <div class="mt-4 max-w-3xl">{{ $jobs->links() }}</div>
@endsection
