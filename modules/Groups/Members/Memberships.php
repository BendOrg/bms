<?php

namespace Modules\Groups\Members;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;

/**
 * Adding people to a group and ending their membership (#367). Both lock the group's row first, then the
 * memberships, then the roles, so two writers on one group take turns and "check there is none, then add one"
 * holds (#193). Each save is audited; nothing is edited away or deleted.
 */
class Memberships
{
    /**
     * Adds a current membership from $from (today when none is given), accepted by $by at once. Refused for a
     * withdrawn group, an organisation, and someone whose membership has not ended or whose request is waiting.
     */
    public function add(Contact $person, Group $group, Contact $by, ?string $from = null): GroupMembership
    {
        return DB::transaction(function () use ($person, $group, $by, $from) {
            $locked = self::lockedGroup($group);
            if ($person->isOrganisation()) {
                throw ValidationException::withMessages(['contact_id' => 'An organisation joins no group.']);
            }
            $from = Dates::from($from, $locked);
            $open = GroupMembership::open()->where('contact_id', $person->id)->where('group_id', $locked->id)->lockForUpdate()->first();
            if ($open !== null) {
                throw ValidationException::withMessages(['contact_id' => $open->state === MembershipState::Requested
                    ? 'They have asked to join already: answer their request instead.'
                    : 'They are in this group already.']);
            }

            $membership = new GroupMembership;
            $membership->contact_id = $person->id;
            $membership->group_id = $locked->id;
            $membership->state = MembershipState::Current;
            $membership->from_date = $from;
            $membership->accepted_by = $by->id;
            $membership->accepted_at = now();
            $membership->save();

            return $membership;
        }, 3);
    }

    /**
     * Accepts a waiting request: the membership is current from $from (today when none is given), accepted by
     * $by. Nobody accepts their own request.
     */
    public function accept(GroupMembership $request, Contact $by, ?string $from = null): GroupMembership
    {
        return DB::transaction(function () use ($request, $by, $from) {
            $locked = self::lockedGroup(Group::query()->findOrFail($request->group_id));
            $fresh = GroupMembership::query()->lockForUpdate()->findOrFail($request->id);
            if ($fresh->withdrawn_at !== null || $fresh->state !== MembershipState::Requested) {
                throw ValidationException::withMessages(['membership' => 'This request is no longer waiting.']);
            }
            if ($fresh->contact_id === $by->id) {
                throw ValidationException::withMessages(['membership' => 'Nobody accepts their own request.']);
            }
            $fresh->state = MembershipState::Current;
            $fresh->from_date = Dates::from($from, $locked);
            $fresh->accepted_by = $by->id;
            $fresh->accepted_at = now();
            $fresh->save();
            $request->setRawAttributes($fresh->getAttributes(), true);

            return $fresh;
        }, 3);
    }

    /**
     * Ends a current membership on $until, its last day (today when none is given), and the person's roles in
     * the group on the same day: a role needs a membership.
     */
    public function end(GroupMembership $membership, Contact $by, ?string $until = null): void
    {
        DB::transaction(function () use ($membership, $by, $until) {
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
            $until = Dates::until($until, $fresh->from_date->toDateString());
            $roles = GroupRole::open()->where('contact_id', $fresh->contact_id)->where('group_id', $fresh->group_id)->lockForUpdate()->get();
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

    /** The current group, locked until the transaction ends; a withdrawn one stops. */
    public static function lockedGroup(Group $group): Group
    {
        return Group::current()->lockForUpdate()->find($group->id)
            ?? throw ValidationException::withMessages(['group_id' => 'This group is withdrawn.']);
    }
}
