<?php

namespace Modules\WorkHours\Pages;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\OwnTasks;
use Modules\WorkHours\Tasks\TaskStatus;

/**
 * What one task row may offer (#220). The list passes $canManage, worked out once per group; the htmx
 * single-row response leaves it out, and the gate is asked here.
 */
class TaskRowComposer
{
    public function __construct(private readonly Request $request) {}

    public function compose(View $view): void
    {
        $data = $view->getData();
        /** @var Task $task */
        $task = $data['task'];
        $user = $this->request->user();
        $group = $task->project->getAttribute('group');
        $closesGroup = $data['canClose'] ?? ($user !== null && Gate::forUser($user)->allows('close-wh-tasks', $group));
        $open = $task->status === TaskStatus::Listed && $task->getAttribute('withdrawn_at') === null;

        $view->with([
            'group' => $group,
            'own' => isset($data['ownTaskIds']) ? in_array($task->id, $data['ownTaskIds'], true) : $user !== null && OwnTasks::includes($user, $task),
            // Opens Record time with this task picked (#470).
            'record' => $user !== null && $open && Gate::forUser($user)->any(['record-own-hours', 'record-for-others']),
            'close' => $closesGroup && $open,
            // Closed by mistake a moment ago: the row itself takes it back (#452).
            'reopen' => $closesGroup && $task->status === TaskStatus::Closed && $task->getAttribute('withdrawn_at') === null,
            // Declining drops the hours on the task, so it is an officer's step (#462).
            'decline' => $user !== null && $open && Gate::forUser($user)->allows('review-tasks'),
            'state' => self::state($task),
        ]);
    }

    /** The badge a task shows: withdrawn, declined, closed or open. */
    public static function state(Task $task): string
    {
        return match (true) {
            $task->getAttribute('withdrawn_at') !== null => 'withdrawn',
            $task->status === TaskStatus::Declined => 'declined',
            $task->status === TaskStatus::Closed => 'closed',
            default => 'open',
        };
    }
}
