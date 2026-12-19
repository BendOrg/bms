<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\AddTask;
use Modules\WorkHours\Tasks\ProjectLists;
use Modules\WorkHours\Tasks\ReviewTask;
use Modules\WorkHours\Tasks\TaskStatus;

class TaskListController extends Controller
{
    public function __construct(private readonly Groups $groups) {}

    public function index(Request $request): View
    {
        $user = $request->user();

        $groups = $this->groups->currentInTreeOrder();
        $managed = $groups->filter(fn (Group $group) => Gate::forUser($user)->allows('manage-group-tasks', $group))->values();

        $projects = ProjectLists::open($groups);

        // Under a withdrawn group only the Treasurer and Secretary are left to settle the tasks (the gate says who).
        $unapproved = Task::query()->open()
            ->whereNull('approved_at')
            ->whereHas('project', fn ($query) => $query->where(fn ($where) => $where
                ->whereIn('group_id', $managed->pluck('id'))
                ->orWhereHas('group', fn ($group) => $group->whereNotNull('withdrawn_at'))))
            ->with(['project.group.parent', 'addedBy'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (Task $task) => $task->project->group->withdrawn_at === null
                || Gate::forUser($user)->allows('manage-group-tasks', $task->project->group))
            ->values();

        return view('workhours::tasks.index', [
            // Only groups with an open project get a card; a convenor starts a group's first project with the form above them.
            'groups' => $groups->filter(fn (Group $group) => $projects->has($group->id))->values(),
            'projects' => $projects,
            'managed' => $managed,
            // A project hangs off a focus group or a team, never the committee itself (#371): ProjectController refuses it.
            'projectGroups' => $managed->reject(fn (Group $group) => $group->isCommittee())->values(),
            'managedIds' => $managed->pluck('id'),
            'unapproved' => $unapproved,
            'canAdd' => $user->withdrawn_at === null && Gate::forUser($user)->allows('add-task'),
            // Declined tasks, for whoever may put one back (#199).
            'declined' => Gate::forUser($user)->allows('review-tasks')
                ? Task::query()->where('status', TaskStatus::Declined)->whereNull('withdrawn_at')->with('project.group.parent')->orderByDesc('declined_at')->orderByDesc('id')->get()
                : collect(),
        ]);
    }

    public function store(Request $request, Project $project, AddTask $addTask): RedirectResponse
    {
        Gate::authorize('add-task');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'scope' => ['nullable', 'string', 'max:400'],
        ], ['name.required' => 'Give the task a name.']);

        $task = $addTask->handle($request->user(), $project, $data['name'], $data['scope'] ?? null);

        return redirect()->to(route('wh.tasks.index')."#project-{$project->id}")->with('status', $task->approved_at !== null
            ? "The task \"{$task->name}\" is on the list."
            : "The task \"{$task->name}\" is on the list. The group's convenors have been told about it.");
    }

    public function approve(Request $request, Task $task, ReviewTask $review): View|RedirectResponse
    {
        return $this->step($request, $task, fn () => $review->approve($request->user(), $task), 'The task is approved.');
    }

    public function decline(Request $request, Task $task, ReviewTask $review): View|RedirectResponse
    {
        $note = $request->input('note');

        return $this->step($request, $task, fn () => $review->decline($request->user(), $task, is_string($note) ? $note : ''), 'The task is declined.');
    }

    public function reinstate(Request $request, Task $task, ReviewTask $review): RedirectResponse
    {
        $review->reinstate($request->user(), $task);

        return redirect()->to(route('wh.tasks.index')."#project-{$task->project_id}")->with('status', 'The task is back on the list, and its hours count again.');
    }

    public function close(Request $request, Task $task, ReviewTask $review): View|RedirectResponse
    {
        return $this->step($request, $task, fn () => $review->close($request->user(), $task), 'The task is closed.');
    }

    /**
     * Runs a review step. An htmx request gets the task's row back, with the problem
     * shown in it when the step is refused; any other request goes back to the list.
     */
    private function step(Request $request, Task $task, \Closure $action, string $done): View|RedirectResponse
    {
        $htmx = $request->hasHeader('HX-Request');
        $error = null;

        try {
            $action();
        } catch (ValidationException $e) {
            if (! $htmx) {
                throw $e;
            }
            $error = collect($e->errors())->flatten()->first();
        }

        if ($htmx) {
            return view('workhours::tasks._row', [
                'task' => $task->refresh()->load(['project.group.parent', 'addedBy']),
                'row' => $request->input('row') === 'review' ? 'review' : 'task',
                'error' => $error,
            ]);
        }

        return redirect()->to(route('wh.tasks.index')."#project-{$task->project_id}")->with('status', $done);
    }
}
