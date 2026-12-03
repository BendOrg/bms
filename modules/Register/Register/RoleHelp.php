<?php

namespace Modules\Register\Register;

use Carbon\CarbonInterface;
use Modules\Register\Models\Occupancy;

/** The little (i) text beside the role choice, built from the policy setting in force. */
class RoleHelp
{
    private const MEANING = [
        'owner' => 'Owns a lot and lives here',
        'tenant' => 'Rents a home here and lives here long term',
        'family' => 'Family member or partner of someone living here',
        'visitor' => 'Stays here for a short time',
        'house_sitter' => 'Lives here for a while to look after the house',
    ];

    /** @throws \Modules\Core\Settings\MissingPolicySetting when no line is in force on the day. */
    public static function for(string $role, CarbonInterface $on): string
    {
        if (! array_key_exists($role, Occupancy::ROLES)) {
            throw new \InvalidArgumentException("Unknown role '{$role}'.");
        }

        $owing = array_filter(array_map('trim', explode(',', setting('wh.roles_owing', $on))));
        $owes = in_array($role, $owing, true) ? 'is responsible for work hours' : 'is not responsible for work hours';

        if ($role === 'other') {
            return "Something else: the Secretary will check what applies. For now this role {$owes}.";
        }

        return self::MEANING[$role].'; this role '.$owes.'.';
    }
}
