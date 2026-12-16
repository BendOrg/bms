<?php

namespace Modules\Register\Api;

use Carbon\CarbonImmutable;

/**
 * Someone owning a lot for a time, as other modules read it. $from is the first day as owner and $to the last
 * (null while it runs on). $id is the ownership's own key, which another module may link its records to.
 */
final readonly class OwnershipRecord
{
    public function __construct(
        public int $id,
        public int $lotId,
        public int $contactId,
        public CarbonImmutable $from,
        public ?CarbonImmutable $to,
        public bool $receivesInvoice,
    ) {}
}
