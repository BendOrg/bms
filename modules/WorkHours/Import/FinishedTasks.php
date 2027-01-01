<?php

namespace Modules\WorkHours\Import;

use Illuminate\Support\Str;
use LogicException;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\TaskStatus;
use Modules\WorkHours\Tasks\TaskWords;

/**
 * The finished tasks the old entries' descriptions become (#442). The old BMS filed entries on groups and projects,
 * never on a task, so what the description says is the task. Entries with the same words in the same project share
 * one. Each is closed, so it takes no new hours, and approved, so its hours are not listed as unapproved. An open
 * task of that name set up by hand is left alone.
 */
final class FinishedTasks
{
    public const NO_DESCRIPTION = 'No description';

    /** What wh_tasks.name holds. */
    public const NAME_LENGTH = 160;

    /** @var array<int, array<string, Task>> by project id, then TaskWords::key() */
    private array $made = [];

    private int $count = 0;

    public function __construct(private readonly Contact $by) {}

    /**
     * Makes the task for this description in the project, unless there is one. The words are the worker's, so the
     * worker is who added it: the audit trail keeps a task's name with that person, and drops it with their data.
     */
    public function make(Project $project, ?string $description, Contact $worker): void
    {
        $name = self::name($description);
        if (isset($this->made[$project->id][TaskWords::key($name)])) {
            return;
        }

        $task = new Task;
        $task->project_id = $project->id;
        $task->name = $name;
        $task->status = TaskStatus::Closed;
        $task->is_board = false;
        $task->added_by = TaskWords::saysNothing($description) ? $this->by->id : $worker->id;
        $task->approved_by = $this->by->id;
        $task->approved_at = now();
        $task->closed_by = $this->by->id;
        $task->closed_at = now();
        $task->save();

        $this->made[$project->id][TaskWords::key($name)] = $task;
        $this->count++;
    }

    /** A task made earlier: entries with its words go to it instead of a new one (#454). */
    public function know(Task $task): void
    {
        $this->made[(int) $task->getAttribute('project_id')][TaskWords::key($task->getAttribute('name'))] ??= $task;
    }

    public function find(Project $project, ?string $description): Task
    {
        return $this->made[$project->id][TaskWords::key(self::name($description))]
            ?? throw new LogicException("No finished task was made in project {$project->id} for a description.");
    }

    public function count(): int
    {
        return $this->count;
    }

    public static function isCut(?string $description): bool
    {
        return mb_strlen(Str::squish((string) $description)) > self::NAME_LENGTH;
    }

    private static function name(?string $description): string
    {
        if (TaskWords::saysNothing($description)) {
            return self::NO_DESCRIPTION;
        }
        $name = Str::squish((string) $description);

        return self::isCut($name) ? mb_substr($name, 0, self::NAME_LENGTH - 1).'…' : $name;
    }
}
