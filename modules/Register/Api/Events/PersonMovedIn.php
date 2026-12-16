<?php

namespace Modules\Register\Api\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Modules\Register\Api\StayRecord;

/**
 * Someone moved into a household, as a home or a stay ($stay->home tells which). Dispatched inside the
 * move's transaction, after the occupancy is saved: a listener that throws undoes the move.
 */
final class PersonMovedIn
{
    use Dispatchable;

    public function __construct(public readonly StayRecord $stay) {}
}
