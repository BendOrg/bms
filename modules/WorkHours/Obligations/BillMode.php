<?php

namespace Modules\WorkHours\Obligations;

/**
 * How a lot's line in the overview is billed. The calculator branches on this, never on the
 * words people read; ObligationWords::billTo() gives those words.
 */
enum BillMode: string
{
    /** One payer for the lot: its owner (or the owner who receives the invoice). */
    case Payer = 'payer';
    case EachPerson = 'each_person';
    case EachHousehold = 'each_household';
    case NotBilled = 'not_billed';
    case NoOwner = 'no_owner';
}
