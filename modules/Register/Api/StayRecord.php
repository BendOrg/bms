<?php

namespace Modules\Register\Api;

use Carbon\CarbonImmutable;

/**
 * Someone living in a household for a time (an occupancy), as other modules read it. $from is the first day
 * there and $to the last (null while it runs on): RegisterReader turns the register's "first day no longer
 * there" into the last day, so no other module needs to know that rule.
 */
final readonly class StayRecord
{
    public function __construct(
        public int $id,
        public int $contactId,
        public int $householdId,
        public string $role,
        public CarbonImmutable $from,
        public ?CarbonImmutable $to,
        public bool $receivesBills,
        /** The household is the person's home, not a stay there (a visitor, a house-sitter, an "other" with an expected end). */
        public bool $home,
    ) {}
}
