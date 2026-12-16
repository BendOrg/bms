<?php

namespace Modules\WorkHours\Register;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Api\RegisterReader;

/** The little (i) text beside a role in the register (whether it owes work hours), built from the policy setting in force. */
class RoleHelp
{
    private const MEANING = [
        'owner' => 'Owns a lot and lives here',
        'tenant' => 'Rents a home here and lives here long term',
        'family' => 'Family member or partner of someone living here',
        'visitor' => 'Stays here for a short time',
        'house_sitter' => 'Lives here for a while to look after the house',
    ];

    /**
     * The role keys that owe work hours on the day.
     *
     * @return list<string>
     *
     * @throws MissingPolicySetting when no line is in force on the day.
     */
    public static function owing(CarbonInterface $on): array
    {
        return array_values(array_filter(array_map('trim', explode(',', setting('wh.roles_owing', $on)))));
    }

    /**
     * The day to read the roles on for a move-in: the move-in date, or the start of the first version of the
     * Work Contributions Policy when the move-in is earlier, so the roll can hold people who moved in years ago.
     * With no version at all the move-in date stays, and reading it stops with the usual message.
     */
    public static function dayFor(CarbonInterface $movedIn): CarbonInterface
    {
        $first = app(PolicySettings::class)->firstInEffectFrom('wh.roles_owing');
        if ($first === null || $movedIn->toDateString() >= $first) {
            return $movedIn;
        }

        return Carbon::createFromFormat('Y-m-d', $first, 'Australia/Sydney')->startOfDay();
    }

    /** @throws MissingPolicySetting when no line is in force on the day. */
    public static function for(string $role, CarbonInterface $on): string
    {
        if (! array_key_exists($role, RegisterReader::ROLES)) {
            throw new \InvalidArgumentException("Unknown role '{$role}'.");
        }

        $owes = in_array($role, self::owing($on), true) ? 'is responsible for work hours' : 'is not responsible for work hours';

        if ($role === 'other') {
            return "Something else: whoever keeps the register will check what applies. For now this role {$owes}.";
        }

        return self::MEANING[$role].'; this role '.$owes.'.';
    }
}
