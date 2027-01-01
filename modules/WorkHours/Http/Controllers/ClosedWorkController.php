<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\TaskStatus;

/**
 * The closed tasks and completed projects of the groups whose tasks the viewer manages, each with a button that
 * reopens it (#452). Nobody else sees the page: an old task's name is what somebody once wrote about their own work.
 */
class ClosedWorkController extends Controller
{
    private const PER_PAGE = 50;

    public function __invoke(Request $request, Groups $groups): View
    {
        $user = $request->user();
        $managed = $groups->currentInTreeOrder()
            ->filter(fn (Group $group): bool => Gate::forUser($user)->allows('manage-group-tasks', $group))->values();
        abort_if($managed->isEmpty(), 403);

        $picked = $managed->firstWhere('id', $request->integer('group'));
        $ids = $picked !== null ? [$picked->id] : $managed->pluck('id')->all();
        $words = trim($request->string('q')->toString());
        $like = '%'.addcslashes($words, '%_\\').'%';

        return view('workhours::tasks.closed', [
            'groups' => $managed,
            'picked' => $picked,
            'words' => $words,
            'projects' => Project::query()->whereIn('group_id', $ids)->whereNotNull('completed_at')->whereNull('withdrawn_at')
                ->when($words !== '', fn (Builder $query) => $query->where('name', 'like', $like))
                ->with(['group.parent', 'completedBy'])->orderByDesc('completed_at')->orderByDesc('id')->get(),
            'tasks' => Task::query()->where('status', TaskStatus::Closed)->whereNull('withdrawn_at')->where('is_board', false)
                ->whereHas('project', fn (Builder $project) => $project->whereIn('group_id', $ids)->whereNull('withdrawn_at'))
                ->when($words !== '', fn (Builder $query) => $query->where(fn (Builder $either) => $either->where('name', 'like', $like)
                    ->orWhereHas('project', fn (Builder $project) => $project->where('name', 'like', $like))))
                ->with(['project.group.parent', 'closedBy'])->orderByDesc('closed_at')->orderByDesc('id')
                ->paginate(self::PER_PAGE)->withQueryString(),
        ]);
    }
}
