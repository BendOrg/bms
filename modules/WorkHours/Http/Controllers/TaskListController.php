<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Groups\Api\Groups;
use Modules\Groups\Members\GroupMemberships;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Groups\GroupPages;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\AddTask;
use Modules\WorkHours\Tasks\ProjectLists;
use Modules\WorkHours\Tasks\ReviewTask;
use Modules\WorkHours\Tasks\TaskStatus;
use Modules\WorkHours\Tasks\TasksToApprove;

class TaskListController extends Controller
{
    public function __construct(private readonly Groups $groups) {}

    public function index(Request $request, TasksToApprove $toApprove): View
    {
        $user = $request->user();

        $groups = $this->groups->currentInTreeOrder();
        $managed = $groups->filter(fn (Group $group) => Gate::forUser($user)->allows('manage-group-tasks', $group))->values();

        $projects = ProjectLists::open($groups, withJobs: true);

        // One box per head (the committee or a focus group), in tree order, with a fold inside for each of its
        // groups that has an open project: its own projects first, then its teams (#417). Only groups with an open
        // project show; a member starts a group's first project with the button above them.
        $heads = [];
        foreach ($groups->filter(fn (Group $group) => $projects->has($group->id)) as $group) {
            $head = $group->kind === 'team' && $group->parent !== null ? $group->parent : $group;
            $groupProjects = $projects->get($group->id);
            $taskCount = $groupProjects->sum(fn (Project $project): int => $project->openCount());
            $heads[$head->id] ??= ['head' => $head, 'projectCount' => 0, 'taskCount' => 0, 'groups' => []];
            $heads[$head->id]['projectCount'] += $groupProjects->count();
            $heads[$head->id]['taskCount'] += $taskCount;
            $heads[$head->id]['groups'][] = ['group' => $group, 'own' => $group->is($head), 'projects' => $groupProjects, 'taskCount' => $taskCount, 'manages' => $managed->contains('id', $group->id)];
        }

        return view('workhours::tasks.index', [
            'heads' => array_values($heads),
            'managed' => $managed,
            'join' => GroupMemberships::joining($user),
            // A project hangs off a focus group or a team, never the committee itself (#371): ProjectController refuses it.
            'projectGroups' => $managed->reject(fn (Group $group) => $group->isCommittee())->values(),
            'managedIds' => $managed->pluck('id'),
            // The same list as the home page's tasks to approve (#396).
            'unapproved' => $toApprove->for($user, $managed),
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

        return redirect()->to(GroupPages::wayBack($request, $project->group_id, "project-{$project->id}", "project-{$project->id}"))->with('status', $task->approved_at !== null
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
        return $this->step($request, $task, fn () => $review->close($request->user(), $task), 'The task is closed. Its hours still count, and "Closed tasks and projects" can reopen it.');
    }

    public function reopen(Request $request, Task $task, ReviewTask $review): View|RedirectResponse
    {
        if ($request->input('back') === 'closed') {
            $review->reopen($request->user(), $task);

            return redirect()->to(GroupPages::closedWork($request))->with('status', "The task \"{$task->name}\" is open again, in {$task->project->group->label()} › {$task->project->name}.");
        }

        return $this->step($request, $task, fn () => $review->reopen($request->user(), $task), 'The task is open again.');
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
