<?php

namespace Modules\WorkHours\Obligations;

/**
 * How a lot's line in the overview is billed. The calculator branches on this, never on the
 * words people read; label() gives those words.
 */
enum BillMode: string
{
    /** One payer for the lot: its owner (or the owner who receives the invoice). */
    case Payer = 'payer';
    case EachPerson = 'each_person';
    case EachHousehold = 'each_household';
    case NotBilled = 'not_billed';
    case NoOwner = 'no_owner';

    /** The "bill to" text of the overview; $payer is the payer's name for Payer. */
    public function label(?string $payer): string
    {
        return match ($this) {
            self::Payer => (string) $payer,
            self::EachPerson => 'each person',
            self::EachHousehold => 'each household',
            self::NotBilled => 'not billed',
            self::NoOwner => 'no owner recorded',
        };
    }
}
