<?php

namespace Modules\WorkHours\Obligations;

/** What an organisation pays for the work hours of its lots, from a date: one row of its work hours deal (#451). */
enum OrgArrangement: string
{
    /** Only the hours its residents did not work, like any lot owner. The one it has when nothing is recorded. */
    case MissingHours = 'missing_hours';

    /** As wh.org_billing says for organisations, and its households' spare hours help each other (#408, #448). */
    case Deal = 'deal';

    /** Nothing, whatever was worked. */
    case Exempt = 'exempt';

    public function label(): string
    {
        return match ($this) {
            self::MissingHours => 'No deal: pays for missing hours only',
            self::Deal => 'The deal: pays as the policy says, spare hours shared',
            self::Exempt => 'Exempt: pays nothing for work hours',
        };
    }

    /** What it does, for a sentence that starts with a date. */
    public function does(): string
    {
        return match ($this) {
            self::MissingHours => 'pays for missing hours only, like any lot owner',
            self::Deal => "has the deal: pays as the policy says for organisations, and its lots share their households' spare hours",
            self::Exempt => 'exempt: pays nothing for work hours',
        };
    }
}
