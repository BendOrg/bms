<?php

namespace Modules\WorkHours\Board;

/** Where a board job stands, from posted to checked (#205). */
enum JobState: string
{
    case Open = 'open';
    case Taken = 'taken';
    case Claimed = 'claimed';
    case Done = 'done';
    case Withdrawn = 'withdrawn';
}
