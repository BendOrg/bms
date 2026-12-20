<?php

namespace Modules\WorkHours\Import;

use LogicException;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\TaskStatus;

/**
 * Finds or makes each place of the old BMS's categories in the new tree: the focus group under the Coordination
 * Committee, its team, the project and the task. A current group, project or task of that name in that place is
 * used again, so what was set up by hand before the import is kept. Each task made is listed, added and approved
 * by the person running the import. Every save is its own short transaction (rule 14); a path is made once.
 */
final class TaskPaths
{
    public const COMMITTEE = 'Coordination Committee';

    /** The committee's team for what was filed on the committee itself: the committee holds no projects. */
    public const COMMITTEE_TEAM = 'General';

    /** @var array<string, Group|Project|Task> by TaskPath::key() */
    private array $made = [];

    private ?Group $committee = null;

    /** @var array<string, int> what was made, by noun */
    private array $counts = ['groups' => 0, 'projects' => 0, 'tasks' => 0];

    public function __construct(private readonly Groups $groups, private readonly Contact $by) {}

    /** Whether the import will add the Coordination Committee: there is no current one yet. */
    public static function committeeMissing(Groups $groups): bool
    {
        return self::currentCommittee($groups) === null;
    }

    public function ensure(TaskPath $path): Group|Project|Task
    {
        return $this->made[$path->key()] ??= $this->make($path);
    }

    /** @return array<string, int> the groups, projects and tasks made (not those found) */
    public function counts(): array
    {
        return $this->counts;
    }

    private function make(TaskPath $path): Group|Project|Task
    {
        if ($path->task !== null) {
            return $this->task($this->project(new TaskPath($path->focusGroup, $path->team, $path->project)), $path->task);
        }
        if ($path->project !== null) {
            $owner = $this->group(new TaskPath($path->focusGroup, $path->team));
            if ($owner->isCommittee()) {
                $owner = $this->group(new TaskPath($path->focusGroup, self::COMMITTEE_TEAM));
            }

            return Project::query()->whereNull('withdrawn_at')->where('group_id', $owner->id)
                ->where('name', trim($path->project))->orderBy('id')->first()
                ?? $this->newProject($owner, $path->project);
        }
        if ($path->team !== null) {
            return $this->child('team', $path->team, $this->group(new TaskPath($path->focusGroup)));
        }

        // A top-level category named as the committee is the committee itself, never a focus group under it.
        $committee = $this->committee();
        if (self::namesCommittee($this->groups, $path->focusGroup, $committee)) {
            return $committee;
        }

        return $this->child('focus_group', $path->focusGroup, $committee);
    }

    /**
     * Whether a top-level category of this name is the committee: the committee's own name as the groups tree
     * compares names (Groups::childNamed), or, before there is a committee, the name the import gives it.
     */
    public static function namesCommittee(Groups $groups, string $name, ?Group $committee): bool
    {
        if ($committee === null) {
            return mb_strtolower(trim($name)) === mb_strtolower(self::COMMITTEE);
        }

        return $groups->childNamed(null, $name)?->is($committee) === true;
    }

    private function group(TaskPath $path): Group
    {
        $group = $this->ensure($path);

        return $group instanceof Group ? $group : throw new LogicException('Expected a group at '.$path->key());
    }

    private function project(TaskPath $path): Project
    {
        $project = $this->ensure($path);

        return $project instanceof Project ? $project : throw new LogicException('Expected a project at '.$path->key());
    }

    private function committee(): Group
    {
        if ($this->committee === null) {
            $this->committee = self::currentCommittee($this->groups);
            if ($this->committee === null) {
                $this->committee = $this->groups->add('committee', self::COMMITTEE, null);
                $this->counts['groups']++;
            }
        }

        return $this->committee;
    }

    private static function currentCommittee(Groups $groups): ?Group
    {
        return $groups->current()->first(fn (Group $group): bool => $group->isCommittee());
    }

    /**
     * The current group of that name under the parent, or a new one of the kind. The name is compared as the
     * groups tree compares it (Groups::childNamed), so a name the tree would refuse is found, never added.
     */
    private function child(string $kind, string $name, Group $parent): Group
    {
        $found = $this->groups->childNamed($parent->id, $name);
        if ($found !== null) {
            return $found;
        }

        $this->counts['groups']++;

        return $this->groups->add($kind, $name, $parent->id);
    }

    private function newProject(Group $group, string $name): Project
    {
        $project = new Project;
        $project->group_id = $group->id;
        $project->name = trim($name);
        $project->save();
        $this->counts['projects']++;

        return $project;
    }

    private function task(Project $project, string $name): Task
    {
        $found = Task::query()->whereNull('withdrawn_at')->where('project_id', $project->id)
            ->where('name', trim($name))->where('status', TaskStatus::Listed)->orderBy('id')->first();
        if ($found !== null) {
            return $found;
        }

        $task = new Task;
        $task->project_id = $project->id;
        $task->name = trim($name);
        $task->status = TaskStatus::Listed;
        $task->is_board = false;
        $task->added_by = $this->by->id;
        $task->approved_by = $this->by->id;
        $task->approved_at = now();
        $task->save();
        $this->counts['tasks']++;

        return $task;
    }
}
