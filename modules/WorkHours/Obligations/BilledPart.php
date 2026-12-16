<?php

namespace Modules\WorkHours\Obligations;

/**
 * Whose hours a bill covers, one person at a time: a resident, or an owner for the days the lot was
 * without residents. $named says whether a vacant-lot owner is named (when several owners owe it).
 */
final readonly class BilledPart
{
    public function __construct(
        public string $name,
        public float $hours,
        public bool $vacantLot = false,
        public bool $named = true,
    ) {}
}
