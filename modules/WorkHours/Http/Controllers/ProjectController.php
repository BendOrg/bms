<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Groups\Api\Groups;
use Modules\WorkHours\Groups\GroupPages;
use Modules\WorkHours\Models\Project;

class ProjectController extends Controller
{
    public function __construct(private readonly Groups $groups) {}

    public function store(Request $request): RedirectResponse
    {
        $group = $this->groups->find($request->integer('group_id'));
        if ($group === null) {
            throw ValidationException::withMessages(['group_id' => 'Pick one of the groups.']);
        }
        if ($group->isCommittee()) {
            throw ValidationException::withMessages(['group_id' => 'The committee holds no projects. Pick one of its teams.']);
        }
        Gate::authorize('manage-group-tasks', $group);

        $data = $request->validate(['name' => ['required', 'string', 'max:120']], ['name.required' => 'Give the project a name.']);

        $project = new Project;
        $project->group_id = $group->id;
        $project->name = trim($data['name']);
        $project->save();

        return redirect()->to(GroupPages::wayBack($request, $group->id, "project-{$project->id}", "project-{$project->id}"))->with('status', "The project \"{$project->name}\" is on the {$group->label()} list.");
    }

    public function complete(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('manage-group-tasks', $project->group);

        if ($project->withdrawn_at !== null) {
            throw ValidationException::withMessages(['project' => 'This project is withdrawn.']);
        }

        if ($project->completed_at === null) {
            $project->completed_at = now();
            $project->completed_by = $request->user()->id;
            $project->save();
        }

        return redirect()->to(GroupPages::wayBack($request, $project->group_id, 'projects', "group-{$project->group_id}"))->with('status', 'The project is completed and leaves the lists. Its hours still count, and "Closed tasks and projects" can reopen it.');
    }

    /** Puts a completed project back on the lists, with the tasks that were open when it was completed (#452). */
    public function reopen(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('manage-group-tasks', $project->group);

        if ($project->completed_at === null || $project->withdrawn_at !== null) {
            throw ValidationException::withMessages(['project' => 'Only a completed project can be reopened.']);
        }
        if ($project->group->withdrawn_at !== null) {
            throw ValidationException::withMessages(['project' => 'The project\'s group is withdrawn, so it takes no open projects.']);
        }

        $project->completed_at = null;
        $project->completed_by = null;
        $project->save();

        return redirect()->to(GroupPages::closedWork($request))->with('status', "The project \"{$project->name}\" is open again, in {$project->group->label()}.");
    }

    /** A project's name may change by an audited save, in any period: the owner's ruling of 2026-12-21 (#417). */
    public function rename(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('manage-group-tasks', $project->group);

        $data = $request->validate(['name' => ['required', 'string', 'max:120']], ['name.required' => 'Give the project a name.']);
        if ($project->withdrawn_at !== null || $project->completed_at !== null) {
            throw ValidationException::withMessages(['project' => 'A completed or withdrawn project keeps its name.']);
        }

        $project->name = trim($data['name']);
        $project->save();

        return redirect()->to(GroupPages::wayBack($request, $project->group_id, "project-{$project->id}", "project-{$project->id}"))->with('status', "The project is now called \"{$project->name}\".");
    }
}
