<?php

namespace Modules\Register\Reports;

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;

/**
 * One thing the leavers job did to one person: made them a leaving user ('leaving') or switched their
 * log-in off ('switched_off'). A detail an entry from before #325 did not record is null.
 */
final readonly class LeaverEvent
{
    /**
     * @param  'leaving'|'switched_off'  $kind
     * @param  ?list<string>  $groupsLeft  community groups left, by name; null when not recorded
     * @param  ?list<string>  $accessGroupsLeft  access groups left, by name; null when not recorded
     */
    public function __construct(
        public CarbonImmutable $happenedAt,
        public string $kind,
        public Contact $contact,
        public ?CarbonImmutable $leftOn,
        public bool $neverConnected,
        public ?int $graceDays,
        public ?int $months,
        public ?array $groupsLeft,
        public ?array $accessGroupsLeft,
    ) {}
}
