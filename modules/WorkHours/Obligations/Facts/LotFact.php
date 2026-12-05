<?php

namespace Modules\WorkHours\Obligations\Facts;

final readonly class LotFact
{
    public function __construct(
        public int $id,
        public string $lotNo,
        public string $streetNo,
        public int $workHourHouseholds,
    ) {}
}
