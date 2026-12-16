<?php

namespace Modules\WorkHours\Obligations;

/**
 * One person's hours on one lot of the period overview.
 */
final readonly class PersonLine
{
    /**
     * @param  list<Note>  $notes
     * @param  float  $billed  hours this person is billed for when each person is billed: their own
     *                         short, or their share of the household's short when hours are shared
     * @param  bool  $vacantOwner  the owner's line for the days the lot is without residents
     * @param  bool  $formerOwner  a vacant-lot owner who no longer owns the lot on the period's last day,
     *                             billed apart from the lot (#209)
     * @param  ?string  $currency  the currency a former owner pays their own bill in, in words; null otherwise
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
        public bool $formerOwner = false,
        public ?string $currency = null,
    ) {}
}
