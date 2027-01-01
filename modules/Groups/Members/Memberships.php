<?php

namespace Modules\Groups\Members;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Throwable;

/**
 * Adding people to a group, asking to join, answering a request and ending a membership (#367, #369). Both lock the group's row first, then the
 * memberships, then the roles, so two writers on one group take turns and "check there is none, then add one"
 * holds (#193). Each save is audited; nothing is edited away or deleted.
 */
class Memberships
{
    /** From the container, which gives it the notifier; without one it only adds, ends and withdraws. */
    public function __construct(private readonly ?JoinNotifier $notifier = null) {}

    private function notifier(): JoinNotifier
    {
        return $this->notifier ?? throw new LogicException('Take Memberships from the container to ask, accept or refuse a request: it needs its notifier.');
    }

    /**
     * Adds a current membership from $from (today when none is given), accepted by $by at once. Refused for a
     * withdrawn group, an organisation, someone whose membership has not ended or whose request is waiting, and a
     * start on or before the last day of their previous membership.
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
            if ($open !== null) {
                throw ValidationException::withMessages(['contact_id' => $open->state === MembershipState::Requested
                    ? 'They have asked to join already: answer their request instead.'
                    : 'They are in this group already.']);
            }
            self::refuseOverlap($person->id, $locked->id, $from);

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
     * $by. Nobody accepts their own request but a system admin (#452).
     */
    public function accept(GroupMembership $request, Contact $by, ?string $from = null): GroupMembership
    {
        return DB::transaction(function () use ($request, $by, $from) {
            $locked = self::lockedGroup(Group::query()->findOrFail($request->group_id));
            $fresh = GroupMembership::query()->lockForUpdate()->findOrFail($request->id);
            if ($fresh->withdrawn_at !== null || $fresh->state !== MembershipState::Requested) {
                throw ValidationException::withMessages(['membership' => 'This request is no longer waiting.']);
            }
            if ($fresh->contact_id === $by->id && ! $by->isSystemAdmin()) {
                throw ValidationException::withMessages(['membership' => 'You cannot accept your own request. Someone else who manages the group\'s members can, or a system admin.']);
            }
            $from = Dates::from($from);
            self::refuseOverlap($fresh->contact_id, $locked->id, $from);
            $fresh->state = MembershipState::Current;
            $fresh->from_date = $from;
            $fresh->accepted_by = $by->id;
            $fresh->accepted_at = now();
            $fresh->save();
            $request->setRawAttributes($fresh->getAttributes(), true);
            self::afterCommit(fn () => $this->notifier()->answered($fresh, true));

            return $fresh;
        }, 3);
    }

    /**
     * Asks to join: a membership in the requested state, which gives no rights and counts nowhere until it is
     * accepted. Refused for the committee (joined by holding a seat), a withdrawn group, an organisation, and
     * someone who is in the group or has asked already. The group's convenors are told once the request is saved.
     */
    public function ask(Contact $person, Group $group): GroupMembership
    {
        return DB::transaction(function () use ($person, $group) {
            $locked = self::lockedGroup($group);
            if ($locked->isCommittee()) {
                throw ValidationException::withMessages(['group_id' => 'The Coordination Committee is joined by holding a seat on it.']);
            }
            if ($person->isOrganisation()) {
                throw ValidationException::withMessages(['group_id' => 'An organisation joins no group.']);
            }
            $open = GroupMembership::open()->where('contact_id', $person->id)->where('group_id', $locked->id)->lockForUpdate()->first();
            if ($open !== null) {
                throw ValidationException::withMessages(['group_id' => $open->state === MembershipState::Requested
                    ? 'You have already asked to join.'
                    : 'You are already in this group.']);
            }

            $request = new GroupMembership;
            $request->contact_id = $person->id;
            $request->group_id = $locked->id;
            $request->state = MembershipState::Requested;
            // A request has no start yet; accepting it sets the day it counts from.
            $request->from_date = BendDate::todayString();
            $request->save();
            self::afterCommit(fn () => $this->notifier()->requested($request));

            return $request;
        }, 3);
    }

    /** Takes back a waiting request: it is withdrawn, not deleted. */
    public function cancel(GroupMembership $request, Contact $by): void
    {
        DB::transaction(function () use ($request, $by) {
            Group::query()->whereKey($request->group_id)->lockForUpdate()->first(['id']);
            $fresh = self::waiting($request);
            $fresh->withdraw($fresh->contact_id === $by->id ? 'Cancelled by the person who asked' : 'Cancelled for the person who asked');
            $request->setRawAttributes($fresh->getAttributes(), true);
        }, 3);
    }

    /** Refuses a waiting request with a note, which the person who asked reads in their email. The request is withdrawn. */
    public function refuse(GroupMembership $request, Contact $by, string $note): void
    {
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['note' => 'Say why, so the person who asked can read it.']);
        }
        DB::transaction(function () use ($request, $by, $note) {
            Group::query()->whereKey($request->group_id)->lockForUpdate()->first(['id']);
            $fresh = self::waiting($request);
            if ($fresh->contact_id === $by->id) {
                throw ValidationException::withMessages(['membership' => 'Nobody answers their own request. Cancel it instead.']);
            }
            $fresh->refusal_note = $note;
            $fresh->save();
            $fresh->withdraw('Refused');
            $request->setRawAttributes($fresh->getAttributes(), true);
            self::afterCommit(fn () => $this->notifier()->answered($fresh, false));
        }, 3);
    }

    /**
     * Leaves a group: the membership ends today. Someone who holds a role in it (current today or open, the
     * test the members page uses) cannot, so nobody steps out of a seat by pressing a button.
     */
    public function leave(Contact $person, Group $group): void
    {
        DB::transaction(function () use ($person, $group) {
            Group::query()->whereKey($group->id)->lockForUpdate()->first(['id']);
            $membership = GroupMembership::open()->where('contact_id', $person->id)->where('group_id', $group->id)
                ->where('state', MembershipState::Current->value)->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['group_id' => 'You are not in this group.']);
            if (self::holdsRole($person->id, $group->id)) {
                throw ValidationException::withMessages(['group_id' => 'You have a role in this group, so you can’t leave it yet. Ask an officer to end the role first.']);
            }

            $this->end($membership, $person);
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
            if (self::holdsRole($fresh->contact_id, $fresh->group_id) && Gate::forUser($by)->denies('manage-group-roles')) {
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
     * role needs a membership: that role is withdrawn first. A waiting request is cancelled or refused instead.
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
                throw ValidationException::withMessages(['membership' => 'This is a request to join: cancel or refuse it instead.']);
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
            throw ValidationException::withMessages(['from' => 'They were still a member then.']);
        }
    }

    /** Whether the person holds a role in the group that is current today or open, locked: the test the members page uses. */
    private static function holdsRole(int $contactId, int $groupId): bool
    {
        return GroupRole::query()->where('contact_id', $contactId)->where('group_id', $groupId)
            ->where(fn ($q) => $q->currentOn(BendDate::today())->orWhere(fn ($open) => $open->open()))->lockForUpdate()->exists();
    }

    /** The request, locked and still waiting. */
    private static function waiting(GroupMembership $request): GroupMembership
    {
        $fresh = GroupMembership::query()->lockForUpdate()->findOrFail($request->id);
        if ($fresh->withdrawn_at !== null || $fresh->state !== MembershipState::Requested) {
            throw ValidationException::withMessages(['membership' => 'This request is no longer waiting.']);
        }

        return $fresh;
    }

    /** Mail goes out once the outermost transaction commits (rule 17); a mail that fails is reported, not thrown at the person. */
    private static function afterCommit(callable $send): void
    {
        DB::afterCommit(function () use ($send) {
            try {
                $send();
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** The current group, locked until the transaction ends; a withdrawn one stops. */
    public static function lockedGroup(Group $group): Group
    {
        return Group::current()->lockForUpdate()->find($group->id)
            ?? throw ValidationException::withMessages(['group_id' => 'This group is withdrawn.']);
    }
}
