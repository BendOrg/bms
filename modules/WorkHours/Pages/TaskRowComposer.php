<?php

namespace Modules\WorkHours\Pages;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\WorkHours\Models\Task;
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
        $managesGroup = $data['canManage'] ?? ($user !== null && Gate::forUser($user)->allows('manage-group-tasks', $group));

        $view->with([
            'group' => $group,
            'manage' => $managesGroup && $task->status === TaskStatus::Listed && $task->getAttribute('withdrawn_at') === null,
            // Closed by mistake a moment ago: the row itself takes it back (#452).
            'reopen' => $managesGroup && $task->status === TaskStatus::Closed && $task->getAttribute('withdrawn_at') === null,
            'own' => $user !== null && $task->added_by === $user->getAuthIdentifier(),
            'state' => self::state($task),
        ]);
    }

    /** The badge a task shows: withdrawn, declined, closed, new (not yet approved) or approved. */
    public static function state(Task $task): string
    {
        return match (true) {
            $task->getAttribute('withdrawn_at') !== null => 'withdrawn',
            $task->status === TaskStatus::Declined => 'declined',
            $task->status === TaskStatus::Closed => 'closed',
            $task->approved_at === null => 'new',
            default => 'approved',
        };
    }
}
