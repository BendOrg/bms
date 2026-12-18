<?php

namespace Modules\WorkHours\Tasks;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;

/**
 * Whether a task (or board job) added by this person is approved as it is added. Whoever may manage every
 * group's tasks always is. Otherwise, only someone holding manage-wh-member-tasks can be, and then the policy says, on the day it is added: while wh.member_tasks_approved
 * is yes, a current member of the group; while it is no, only a current convenor. A missing setting stops
 * with a clear message (MissingPolicySetting); there is no default.
 */
class ApprovesOnAdd
{
    public function __construct(private readonly Groups $groups, private readonly PolicySettings $settings) {}

    public function check(Contact $by, Group $group, CarbonImmutable $day): bool
    {
        if (Gate::forUser($by)->allows('manage-any-group-tasks')) {
            return true;
        }
        if ($by->withdrawn_at !== null || $group->withdrawn_at !== null) {
            return false;
        }

        // The same ability the manage-group-tasks gate asks of a member: no ability, no approval.
        if (Gate::forUser($by)->denies('manage-wh-member-tasks')) {
            return false;
        }

        return $this->settings->yes('wh.member_tasks_approved', $day)
            ? $this->groups->isMember($by->id, $group)
            : $this->groups->convenes($by->id, $group);
    }
}
