<?php

namespace Modules\WorkHours\Board;

use Illuminate\Database\Eloquent\Builder;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Tasks\TaskStatus;

/**
 * The job board's lists, read in one place: the job board itself, and the home page's board jobs to check (#396),
 * so the two never disagree.
 */
final class BoardLists
{
    /**
     * Jobs in one state, with their group, soonest needed first. Open jobs are narrowed to live ones by the caller.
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
}
