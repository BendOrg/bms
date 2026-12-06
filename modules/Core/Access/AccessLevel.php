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

    /**
     * The levels that are a log-in, which is every level but None.
     *
     * @return list<self>
     */
    public static function logins(): array
    {
        return array_values(array_filter(self::cases(), fn (self $level) => $level !== self::None));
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
        };
    }
}
