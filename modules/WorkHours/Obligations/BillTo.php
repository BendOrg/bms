<?php

namespace Modules\WorkHours\Obligations;

/** The setting wh.bill_to: who receives the bill for a lot's hours not worked. */
enum BillTo: string
{
    case LotOwner = 'lot_owner';
    case Person = 'person';
    case Household = 'household';
}
