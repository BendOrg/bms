<?php

namespace Modules\WorkHours\Obligations;

/**
 * One person's hours on one lot of the period overview.
 */
final readonly class PersonLine
{
    /**
     * @param  list<string>  $notes
     * @param  float  $billed  hours this person is billed for when each person is billed: their own
     *                         short, or their share of the household's short when hours are shared
     * @param  bool  $vacantOwner  the owner's line for the days the lot is without residents
     */
    public function __construct(
        public int $personId,
        public string $name,
        public float $owed,
        public float $done,
        public float $short,
        public array $notes,
        public float $billed,
        public bool $vacantOwner = false,
        public ?int $householdId = null,
    ) {}
}
