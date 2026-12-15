<?php

namespace Modules\WorkHours\Obligations\Facts;

final readonly class LotFact
{
    public function __construct(
        public int $id,
        public string $lotNo,
        /** Every current household on the lot: an organisation billed all hours pays for each of them. */
        public int $households,
    ) {}
}
