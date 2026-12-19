<?php

namespace Modules\WorkHours\Board;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Tasks\TaskStatus;

/**
 * The job board's lists, read in one place: the job board itself, and the home page's board jobs to check (#396),
 * so the two never disagree.
 */
final class BoardLists
{
    /**
     * Jobs in one state, with their group, soonest needed first. Open jobs are narrowed to live ones by the caller;
     * a claimed job stays to be checked even under a completed project or a withdrawn group.
     *
     * @return Builder<BoardJob>
     */
    public static function inState(JobState $state): Builder
    {
        return BoardJob::query()
            ->where('state', $state)
            ->whereNull('withdrawn_at')
            ->whereHas('task', fn (Builder $task) => $task->whereNull('withdrawn_at')->where('status', TaskStatus::Listed))
            ->with('task.project.group.parent')
            ->orderByRaw('needed_by IS NULL')
            ->orderBy('needed_by')
            ->orderBy('id');
    }

    /**
     * The claimed jobs the viewer may check, done or not finished: one gate check per claimed job.
     *
     * @param  list<string>  $with  what else the caller's page reads of each job
     * @return Collection<int, BoardJob>
     */
    public static function toCheck(Contact $viewer, array $with = []): Collection
    {
        return self::inState(JobState::Claimed)
            ->with($with)
            ->get()
            ->filter(fn (BoardJob $job) => Gate::forUser($viewer)->allows('check-board-job', $job))
            ->values();
    }
}
