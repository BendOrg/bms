<?php

namespace Modules\Register\Api\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Modules\Register\Api\OwnershipRecord;

/**
 * An ownership of a lot began, or its end was set ($ownership->to is the last day as owner). A sale that
 * replaces the owners announces each ended ownership and then the new one. Dispatched after the save,
 * inside its transaction where there is one: a listener that throws undoes the change.
 */
final class OwnershipChanged
{
    use Dispatchable;

    public function __construct(public readonly OwnershipRecord $ownership) {}
}
