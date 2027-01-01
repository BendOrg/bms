<?php

namespace Modules\Groups\Members;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;

/**
 * Adding people to a group, joining and leaving one, and ending a membership (#367, #460). Nobody approves a
 * membership: Bend trusts its people, and anyone may join any focus group or team. Each step locks the group's row
 * first, then the memberships, then the roles, so two writers on one group take turns and "check there is none,
 * then add one" holds (#193). Each save is audited; nothing is edited away or deleted.
 */
class Memberships
{
    /**
     * Adds a current membership from $from (today when none is given), noted as accepted by $by. Refused for a
     * withdrawn group, an organisation, someone whose membership has not ended, and a start on or before the last
     * day of their previous membership. A request to join left from before #460 becomes the membership.
     */
    public function add(Contact $person, Group $group, Contact $by, ?string $from = null): GroupMembership
    {
        return DB::transaction(function () use ($person, $group, $by, $from) {
            $locked = self::lockedGroup($group);
            if ($person->isOrganisation()) {
                throw ValidationException::withMessages(['contact_id' => 'An organisation joins no group.']);
            }
            $from = Dates::from($from);
            $open = GroupMembership::open()->where('contact_id', $person->id)->where('group_id', $locked->id)->lockForUpdate()->first();
            if ($open?->state === MembershipState::Current) {
                throw ValidationException::withMessages(['contact_id' => 'They are in this group already.']);
            }
            self::refuseOverlap($person->id, $locked->id, $from);

            return self::start($open ?? new GroupMembership, $person->id, $locked->id, $from, $by);
        }, 3);
    }

    /**
     * Joins a group: a member from today, at once (#460). Someone who left it today carries on as they were, and
     * someone who is in it already stays as they are. Refused for the committee (joined by holding a seat), a
     * withdrawn group and an organisation.
     */
    public function join(Contact $person, Group $group, Contact $by): GroupMembership
    {
        return DB::transaction(function () use ($person, $group, $by) {
            $locked = self::lockedGroup($group);
            self::refuseCommittee($locked);
            $current = GroupMembership::query()->whereNull('withdrawn_at')->where('contact_id', $person->id)->where('group_id', $locked->id)
                ->where('state', MembershipState::Current->value)
                ->where(fn ($q) => $q->whereNull('until_date')->orWhere('until_date', '>=', BendDate::todayString()))
                ->orderByDesc('from_date')->lockForUpdate()->first();
            if ($current === null) {
                return $this->add($person, $locked, $by);
            }
            if ($current->until_date !== null) {
                $current->carryOn();
            }

            return $current;
        }, 3);
    }

    /**
     * Changes the day a membership started, to any day in the past (#460): Bend's groups are older than BMS. The
     * membership is withdrawn with the reason and one from the right day takes its place, so both stay on record.
     * The new day may not come after a role held in it began, nor on or before the last day of an earlier membership.
     */
    public function startOn(GroupMembership $membership, Contact $by, string $from): GroupMembership
    {
        return DB::transaction(function () use ($membership, $by, $from) {
            $locked = self::lockedGroup(Group::query()->findOrFail($membership->group_id));
            self::refuseCommittee($locked);
            $fresh = GroupMembership::query()->lockForUpdate()->findOrFail($membership->id);
            if ($fresh->withdrawn_at !== null || $fresh->until_date !== null || $fresh->state !== MembershipState::Current) {
                throw ValidationException::withMessages(['from' => 'This membership has changed since you opened the page. Open the page again.']);
            }
            if (trim($from) === '') {
                throw ValidationException::withMessages(['from' => 'Give the day the membership started.']);
            }
            $from = Dates::from($from);
            $began = $fresh->from_date->toDateString();
            if ($from === $began) {
                return $fresh;
            }
            self::refuseOverlap($fresh->contact_id, $locked->id, $from);
            $role = GroupRole::query()->whereNull('withdrawn_at')->where('contact_id', $fresh->contact_id)->where('group_id', $locked->id)
                ->where('from_date', '>=', $began)->orderBy('from_date')->lockForUpdate()->first();
            if ($role !== null && $role->from_date->toDateString() < $from) {
                throw ValidationException::withMessages(['from' => "The role as {$role->role->label()} began on {$role->from_date->format('j M Y')}. Choose that day or an earlier one."]);
            }

            $fresh->withdraw("The start day was changed to {$from}");

            return self::start(new GroupMembership, $fresh->contact_id, $locked->id, $from, $by);
        }, 3);
    }

    /**
     * Makes the person a member on the day, because they worked for the group that day (#460): their next membership
     * starts on it instead, or a new one does. It stays open, unless they no longer take part at Bend ($stays false):
     * then it is that day's alone. A day they were a member already changes nothing. Returns whether anything changed.
     */
    public function includeDay(Contact $person, Group $group, Contact $by, string $day, bool $stays = true): bool
    {
        return DB::transaction(function () use ($person, $group, $by, $day, $stays) {
            $locked = self::lockedGroup($group);
            self::refuseCommittee($locked);
            $day = Dates::from($day);
            $memberships = GroupMembership::query()->whereNull('withdrawn_at')->where('contact_id', $person->id)->where('group_id', $locked->id)
                ->where('state', MembershipState::Current->value)->orderBy('from_date')->lockForUpdate()->get();
            $on = fn (GroupMembership $m): bool => $m->from_date->toDateString() <= $day && ($m->until_date === null || $m->until_date->toDateString() >= $day);
            if ($memberships->contains($on)) {
                return false;
            }
            $next = $memberships->first(fn (GroupMembership $m): bool => $m->from_date->toDateString() > $day);
            if ($next === null) {
                $added = $this->add($person, $locked, $by, $day);
                if (! $stays) {
                    $added->endOn($day);
                }

                return true;
            }
            $until = $next->until_date?->toDateString();
            $next->withdraw("The start day was changed to {$day}, when they worked for the group");
            $earlier = self::start(new GroupMembership, $person->id, $locked->id, $day, $by);
            if ($until !== null) {
                $earlier->endOn($until);
            }

            return true;
        }, 3);
    }

    private static function start(GroupMembership $membership, int $contactId, int $groupId, string $from, Contact $by): GroupMembership
    {
        $membership->contact_id = $contactId;
        $membership->group_id = $groupId;
        $membership->state = MembershipState::Current;
        $membership->from_date = $from;
        $membership->accepted_by = $by->id;
        $membership->accepted_at = now();
        $membership->save();

        return $membership;
    }

    private static function refuseCommittee(Group $group): void
    {
        if ($group->isCommittee()) {
            throw ValidationException::withMessages(['group_id' => 'The Coordination Committee is joined by holding a seat on it.']);
        }
    }

    /**
     * Leaves a group: the membership ends today, and so does being its convenor (#460). A seat on the committee is
     * given up through an officer, so nobody steps out of one by pressing a button.
     */
    public function leave(Contact $person, Group $group, ?Contact $by = null): void
    {
        DB::transaction(function () use ($person, $group, $by) {
            $locked = Group::query()->whereKey($group->id)->lockForUpdate()->firstOrFail();
            if ($locked->isCommittee()) {
                throw ValidationException::withMessages(['group_id' => 'You are on the Coordination Committee through your seat. Ask an officer to end it.']);
            }
            $membership = GroupMembership::open()->where('contact_id', $person->id)->where('group_id', $group->id)
                ->where('state', MembershipState::Current->value)->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['group_id' => 'You are not in this group.']);

            $this->finish($membership, $by ?? $person, null, true);
        }, 3);
    }

    /**
     * Ends a current membership on $until, its last day (today when none is given), and the person's roles in
     * the group on the same day: a role needs a membership. Ending it for someone who holds a role in the group
     * (current today or open) ends that role too, so only someone who may end roles does it, whichever page
     * asks (#367).
     */
    public function end(GroupMembership $membership, Contact $by, ?string $until = null): void
    {
        $this->finish($membership, $by, $until, false);
    }

    /** @param  bool  $leaving  the person leaves by themselves, and may give up their own role with it */
    private function finish(GroupMembership $membership, Contact $by, ?string $until, bool $leaving): void
    {
        DB::transaction(function () use ($membership, $by, $until, $leaving) {
            Group::query()->whereKey($membership->group_id)->lockForUpdate()->first(['id']);
            $fresh = GroupMembership::query()->lockForUpdate()->findOrFail($membership->id);
            if ($fresh->withdrawn_at !== null) {
                throw ValidationException::withMessages(['membership' => 'This membership was withdrawn.']);
            }
            if ($fresh->state !== MembershipState::Current) {
                throw ValidationException::withMessages(['membership' => 'This is a request to join, not a membership.']);
            }
            if ($fresh->until_date !== null) {
                throw ValidationException::withMessages(['membership' => 'This membership has already ended.']);
            }
            if (! $leaving && self::holdsRole($fresh->contact_id, $fresh->group_id) && Gate::forUser($by)->denies('manage-group-roles')) {
                throw ValidationException::withMessages(['membership' => 'They have a role in this group. An officer has to end that role first.']);
            }
            $until = Dates::until($until, $fresh->from_date->toDateString());
            // The roles still open, and those that ended after a back-dated last day: none outlives the membership.
            $roles = GroupRole::current()->where('contact_id', $fresh->contact_id)->where('group_id', $fresh->group_id)
                ->where(fn ($q) => $q->whereNull('until_date')->orWhere('until_date', '>', $until))->lockForUpdate()->get();
            foreach ($roles as $role) {
                if ($role->from_date->toDateString() > $until) {
                    throw ValidationException::withMessages(['until' => "Their role as {$role->role->label()} began after that day. End the role first, or choose a later day."]);
                }
            }

            foreach ($roles as $role) {
                $role->endOn($until, $by->id);
            }
            $fresh->endOn($until);
            $membership->setRawAttributes($fresh->getAttributes(), true);
        }, 3);
    }

    /**
     * Withdraws a membership entered by mistake, with a reason: it then never counted, on any day (design,
     * "Members and roles"). Refused while the person holds or held a role in the group on any of its days, as a
     * role needs a membership: that role is withdrawn first.
     */
    public function withdraw(GroupMembership $membership, string $reason): void
    {
        DB::transaction(function () use ($membership, $reason) {
            Group::query()->whereKey($membership->group_id)->lockForUpdate()->first(['id']);
            $fresh = GroupMembership::query()->lockForUpdate()->findOrFail($membership->id);
            if ($fresh->withdrawn_at !== null) {
                throw ValidationException::withMessages(['membership' => 'This membership was withdrawn.']);
            }
            if ($fresh->state !== MembershipState::Current) {
                throw ValidationException::withMessages(['membership' => 'This is a request to join, not a membership.']);
            }
            $roles = GroupRole::current()->where('contact_id', $fresh->contact_id)->where('group_id', $fresh->group_id)
                ->where(fn ($q) => $q->whereNull('until_date')->orWhere('until_date', '>=', $fresh->from_date->toDateString()));
            if ($fresh->until_date !== null) {
                $roles->where('from_date', '<=', $fresh->until_date->toDateString());
            }
            if ($roles->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['membership' => 'They hold or held a role in this group as this member. Withdraw the role first.']);
            }

            $fresh->withdraw($reason);
            $membership->setRawAttributes($fresh->getAttributes(), true);
        }, 3);
    }

    /** A new membership starts after the last day of the person's earlier ones in the group, so no two overlap. */
    private static function refuseOverlap(int $contactId, int $groupId, string $from): void
    {
        $overlaps = GroupMembership::current()->where('contact_id', $contactId)->where('group_id', $groupId)
            ->where('state', MembershipState::Current->value)->where('until_date', '>=', $from)->lockForUpdate()->exists();
        if ($overlaps) {
            throw ValidationException::withMessages(['from' => 'An earlier membership of this group still ran on that day. Choose a later day.']);
        }
    }

    /** Whether the person holds a role in the group that is current today or open, locked: the test the members page uses. */
    private static function holdsRole(int $contactId, int $groupId): bool
    {
        return GroupRole::query()->where('contact_id', $contactId)->where('group_id', $groupId)
            ->where(fn ($q) => $q->currentOn(BendDate::today())->orWhere(fn ($open) => $open->open()))->lockForUpdate()->exists();
    }

    /** The current group, locked until the transaction ends; a withdrawn one stops. */
    public static function lockedGroup(Group $group): Group
    {
        return Group::current()->lockForUpdate()->find($group->id)
            ?? throw ValidationException::withMessages(['group_id' => 'This group is withdrawn.']);
    }
}
