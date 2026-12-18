<?php

namespace Modules\Groups\Members;

/**
 * Where a membership stands (#367): asked for and waiting for a convenor, which counts nowhere, or current,
 * which counts from its "from" day to its "until" day.
 */
enum MembershipState: string
{
    case Requested = 'requested';
    case Current = 'current';
}
