<?php

namespace Modules\WorkHours\Obligations;

/**
 * Hours a person owes in a period, the days they were counted for and why.
 */
final readonly class Owed
{
    /**
     * @param  list<string>  $notes
     */
    public function __construct(
        public float $hours,
        public int $days,
        public array $notes,
    ) {}
}
