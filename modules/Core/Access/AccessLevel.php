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
    case None = 'none';
    case FormerResident = 'former_resident';

    /**
     * The levels that are a log-in, which is every level but None. Former resident is one:
     * it signs in, to its own pages only.
     *
     * @return list<self>
     */
    public static function logins(): array
    {
        return array_values(array_filter(self::cases(), fn (self $level) => $level !== self::None));
    }

    /**
     * The levels an invitation gives. Nobody is invited as a former resident: the nightly
     * job sets that level when someone leaves.
     *
     * @return list<self>
     */
    public static function invitable(): array
    {
        return array_values(array_filter(self::logins(), fn (self $level) => $level !== self::FormerResident));
    }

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
            self::None => 'No log-in',
            self::FormerResident => 'Former resident',
        };
    }
}
