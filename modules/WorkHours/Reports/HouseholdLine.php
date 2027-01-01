<?php

namespace Modules\WorkHours\Reports;

use Modules\Core\Values\Hours;

/** What one household did in a period, by person and by task; with no id, what people who lived in no household did. */
final readonly class HouseholdLine
{
    /**
     * @param  list<PersonHours>  $people  everyone who lived there in the period, those who did nothing too, by name
     * @param  list<TaskHours>  $tasks  most hours first
     */
    public function __construct(
        public ?int $id,
        public ?string $lotNo,
        public string $label,
        public Hours $hours,
        public array $people,
        public array $tasks,
    ) {}
}
