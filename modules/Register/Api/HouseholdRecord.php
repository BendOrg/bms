<?php

namespace Modules\Register\Api;

/** A current household on a lot, as other modules read it. */
final readonly class HouseholdRecord
{
    public function __construct(
        public int $id,
        public int $lotId,
        public string $label,
    ) {}
}
