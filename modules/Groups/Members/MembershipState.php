<?php

namespace Modules\Groups\Members;

/**
 * Where a membership stands (#367): current, which counts from its "from" day to its "until" day, or requested,
 * which counts nowhere. Nobody asks to join any more (#460): a requested row is left from before, and becomes
 * current when the person joins.
 */
enum MembershipState: string
{
    case Requested = 'requested';
    case Current = 'current';
}
