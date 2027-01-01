<?php

namespace Modules\WorkHours\Reports;

use Modules\Core\Values\Hours;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;

/** The hours a household or a person did on one task in a period. */
final readonly class TaskHours
{
    /**
     * @param  list<PersonHours>  $people  who did them, most hours first
     * @param  list<Entry>  $entries  by day
     */
    public function __construct(public Task $task, public Hours $hours, public array $people, public array $entries) {}
}
