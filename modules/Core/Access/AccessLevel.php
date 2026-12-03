<?php

namespace Modules\Core\Access;

enum AccessLevel: string
{
    case Treasurer = 'treasurer';
    case Bookkeeper = 'bookkeeper';
    case Secretary = 'secretary';
    case Convenor = 'convenor';
    case Neighbour = 'neighbour';
    case HouseSitter = 'house_sitter';
    case Auditor = 'auditor';
    case SapphsKeeper = 'sapphs_keeper';

    public function label(): string
    {
        return match ($this) {
            self::Treasurer => 'Treasurer',
            self::Bookkeeper => 'Bookkeeper',
            self::Secretary => 'Secretary',
            self::Convenor => 'Convenor',
            self::Neighbour => 'Neighbour',
            self::HouseSitter => 'House-sitter',
            self::Auditor => 'Auditor',
            self::SapphsKeeper => 'SAPPHS keeper',
        };
    }
}
