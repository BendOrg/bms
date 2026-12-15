<?php

namespace Modules\WorkHours\Reports;

/** One person's work hours in a household for a period: owed, done, and left (owed less done, never below zero). */
final readonly class PersonFigures
{
    use ShowsHours;

    public function __construct(public int $personId, public string $name, public float $owed, public float $done, public float $left) {}
}
