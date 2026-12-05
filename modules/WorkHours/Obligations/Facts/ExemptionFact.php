<?php

namespace Modules\WorkHours\Obligations\Facts;

use Carbon\CarbonImmutable;

/**
 * A share (1 full, 0.5 half) of a person's hours let off by a decision.
 */
final readonly class ExemptionFact
{
    public function __construct(
        public int $personId,
        public CarbonImmutable $from,
        public ?CarbonImmutable $to,
        public float $share,
        public string $decisionRef,
    ) {}
}
