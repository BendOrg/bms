<?php

namespace Modules\WorkHours\Reports;

use Modules\Core\Models\Contact;
use Modules\Core\Values\Hours;

/** One person's hours in a period: in a household, on a task or in all. */
final readonly class PersonHours
{
    public string $name;

    public function __construct(public Contact $person, public Hours $hours, public int $entries)
    {
        $this->name = (string) $person->getAttribute('name');
    }
}
