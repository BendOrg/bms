<?php

namespace Modules\WorkHours\Obligations;

/**
 * One line of the shortfall list the Treasurer checks before invoicing.
 */
final readonly class ShortfallLine
{
    public function __construct(
        public string $payer,
        public string $lotNo,
        public float $hours,
        public float $amount,
        public string $description,
    ) {}
}
