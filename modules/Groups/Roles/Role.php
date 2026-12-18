<?php

namespace Modules\Groups\Roles;

use Modules\Groups\Models\Group;

/**
 * What a person is called in a group (#367). The three officer seats sit on the Coordination Committee because
 * the Act names them, so they are a fixed list here rather than a policy setting (a name, not a rule value). A
 * representative also sits on the committee and speaks for one focus group, one team or one organisation; a
 * convenor runs a focus group or a team. A role grants no ability by itself (rule 8).
 */
enum Role: string
{
    case Facilitator = 'facilitator';
    case Secretary = 'secretary';
    case Treasurer = 'treasurer';
    case Convenor = 'convenor';
    case Representative = 'representative';

    /** The seats the Act requires on the committee, in the order the committee's page shows them. */
    public const OFFICER_SEATS = [self::Facilitator, self::Secretary, self::Treasurer];

    public function label(): string
    {
        return match ($this) {
            self::Facilitator => 'Facilitator',
            self::Secretary => 'Secretary',
            self::Treasurer => 'Treasurer',
            self::Convenor => 'Convenor',
            self::Representative => 'Representative',
        };
    }

    public function isOfficerSeat(): bool
    {
        return in_array($this, self::OFFICER_SEATS, true);
    }

    /** Whether the role is held in the group: the seats and representatives on the committee, a convenor elsewhere. */
    public function fitsOn(Group $group): bool
    {
        return $this === self::Convenor ? ! $group->isCommittee() : $group->isCommittee();
    }

    /** Where the role is held, in words, for a refusal. */
    public function place(): string
    {
        return match ($this) {
            self::Convenor => 'A convenor convenes a focus group or a team.',
            self::Representative => 'A representative sits on the Coordination Committee.',
            default => "The {$this->label()} sits on the Coordination Committee.",
        };
    }
}
