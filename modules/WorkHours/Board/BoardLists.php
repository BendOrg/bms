<?php

namespace Modules\WorkHours\Board;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\TaskStatus;

/**
 * The job board's lists, read in one place: the job board itself, and the home page's board jobs to check (#396),
 * so the two never disagree.
 */
final class BoardLists
{
    /**
     * The job's task with its group and the hours recorded on it, as BoardJob::hoursDone() reads them.
     *
     * @param  BelongsTo<Task, BoardJob>  $task
     */
    public static function withHours(BelongsTo $task): void
    {
        $task->with('project.group.parent')->withSum(['entries as hours_done' => fn (Builder $entry) => $entry->whereNull('withdrawn_at')], 'hours');
    }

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
            ->with(['task' => self::withHours(...)])
            ->orderByRaw('needed_by IS NULL')
            ->orderBy('needed_by')
            ->orderBy('id');
    }
}
