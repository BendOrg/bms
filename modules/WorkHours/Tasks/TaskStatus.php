<?php

namespace Modules\WorkHours\Tasks;

/** Where a task stands: on the list, declined by the group, or closed to new hours (#205). */
enum TaskStatus: string
{
    case Listed = 'listed';
    case Declined = 'declined';
    case Closed = 'closed';
}
