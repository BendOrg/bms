<?php

namespace Modules\WorkHours\Reports;

/**
 * A household's work hours for a period, as a viewer may see them. $people is null when the viewer may see only
 * the totals. The vacant lot share has no household ($householdId null) and never lists people.
 */
final readonly class HouseholdFigures
{
    use ShowsHours;

    /** @param list<PersonFigures>|null $people */
    public function __construct(public ?int $householdId, public string $label, public int $lotId, public string $lotNo,
        public float $owed, public float $done, public float $left, public ?array $people) {}
}
