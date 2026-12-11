<?php

namespace Modules\WorkHours\Obligations\Facts;

use Carbon\CarbonImmutable;

/**
 * A person living on a lot in a role, from one day to another (open when still there).
 */
final readonly class StayFact
{
    public function __construct(
        public int $personId,
        public int $lotId,
        public int $householdId,
        public string $role,
        public CarbonImmutable $from,
        public ?CarbonImmutable $to,
        public bool $receivesBills = false,
    ) {}
}
