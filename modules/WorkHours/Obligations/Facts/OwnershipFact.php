<?php

namespace Modules\WorkHours\Obligations\Facts;

use Carbon\CarbonImmutable;

/**
 * A person or an organisation owning a lot, from one day to another (open when still owned).
 */
final readonly class OwnershipFact
{
    public function __construct(
        public int $lotId,
        public ?int $personId,
        public ?int $organisationId,
        public string $ownerName,
        public bool $receivesInvoice,
        public CarbonImmutable $from,
        public ?CarbonImmutable $to,
    ) {}
}
