<?php

namespace Modules\Register\Api\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Modules\Register\Api\StayRecord;

/**
 * Someone's home or stay ended: $stay->to is their last day there, which may lie ahead. Dispatched inside
 * the move's transaction, after the occupancy is saved: a listener that throws undoes the move-out.
 */
final class PersonMovedOut
{
    use Dispatchable;

    public function __construct(public readonly StayRecord $stay) {}
}
