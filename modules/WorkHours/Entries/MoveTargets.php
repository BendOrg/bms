<?php

namespace Modules\WorkHours\Entries;

use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\PickerSteps;
use Modules\WorkHours\Tasks\ProjectLists;

/** The tasks an entry may move to (#417), as the Record time list shows them: one rule with MoveEntry (Task::scopeMoveTarget). */
final class MoveTargets
{
    public function __construct(private readonly Groups $groups) {}

    /**
     * Per group (the committee left out), every target task as "group › project › task", with its picker steps.
     *
     * @return list<array{label: string, tasks: list<array{id: int, text: string, steps: string}>}>
     */
    public function all(): array
    {
        $shown = $this->groups->currentInTreeOrder();
        $projects = ProjectLists::open($shown);
        $allowed = Task::query()->moveTarget()->whereIn('id', $projects->flatten(1)->flatMap(fn ($project) => $project->tasks->pluck('id')))->pluck('id')->all();
        $targets = [];
        foreach ($shown->reject(fn (Group $group) => $group->isCommittee()) as $group) {
            $tasks = [];
            foreach ($projects->get($group->id, collect()) as $project) {
                $project->setRelation('group', $group);
                foreach ($project->tasks->whereIn('id', $allowed) as $open) {
                    $open->setRelation('project', $project);
                    $tasks[] = ['id' => $open->id, 'text' => $open->path(), 'steps' => PickerSteps::of($group, $project->name.' › '.$open->name)];
                }
            }
            if ($tasks !== []) {
                $targets[] = ['label' => $group->label(), 'tasks' => $tasks];
            }
        }

        return $targets;
    }
}
