<?php

namespace Modules\WorkHours\Obligations\Facts;

use Carbon\CarbonImmutable;

/**
 * A contact owning a lot, from one day to another (open when still owned). The owner is an
 * organisation when its contact has an organisation name.
 */
final readonly class OwnershipFact
{
    public function __construct(
        public int $lotId,
        public int $contactId,
        public bool $isOrganisation,
        public string $ownerName,
        public bool $receivesInvoice,
        public CarbonImmutable $from,
        public ?CarbonImmutable $to,
        /** The currency the owner pays the work-hour bill in for this period: dollars, alternative, or null when not recorded. */
        public ?string $currency = null,
    ) {}
}
