<?php

namespace Modules\Register\Api;

/** A current lot, as other modules read it. */
final readonly class LotRecord
{
    public function __construct(
        public int $id,
        public string $lotNo,
    ) {}
}
