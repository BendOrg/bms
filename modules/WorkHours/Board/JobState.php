<?php

namespace Modules\WorkHours\Board;

/**
 * Where a board job stands (#205). Claiming one makes it done. "Claimed" is only on jobs claimed while the group still
 * checked them (before #462), and means done too.
 */
enum JobState: string
{
    case Open = 'open';
    case Taken = 'taken';
    case Claimed = 'claimed';
    case Done = 'done';
    case Withdrawn = 'withdrawn';
}
