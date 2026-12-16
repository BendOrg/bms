<?php

namespace Modules\WorkHours\Obligations;

/** The setting wh.vacant_lot_owners_owing: which owners of a lot without residents owe its hours. */
enum VacantLotOwners: string
{
    case One = 'one';
    case Each = 'each';
}
