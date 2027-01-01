<?php

namespace Modules\WorkHours\Reports;

use Modules\Core\Models\Contact;
use Modules\Core\Values\Hours;

/** One person's hours in a period: in a household, on a task or in all. */
final readonly class PersonHours
{
    public string $name;

    /** @param  ?string  $listedUnder  the lots this person's hours are listed under, when none are in this household */
    public function __construct(public Contact $person, public Hours $hours, public int $entries, public ?string $listedUnder = null)
    {
        $this->name = (string) $person->getAttribute('name');
    }
}
