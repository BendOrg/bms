<?php

namespace Modules\WorkHours\Obligations;

/** The setting wh.carry_over: whose extra hours may count in the period before or after. */
enum CarryOverRule: string
{
    case None = 'none';
    case VacantNonresident = 'vacant_nonresident';
    case Everyone = 'everyone';
}
