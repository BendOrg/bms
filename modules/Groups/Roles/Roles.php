<?php

namespace Modules\Groups\Roles;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Groups\Api\Groups;
use Modules\Groups\Members\Dates;
use Modules\Groups\Members\Memberships;
use Modules\Groups\Members\MembershipState;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;

/**
 * Giving and ending roles (#367). A person may hold any number of roles and a representative's role any number
 * of holders, but a group has one convenor at a time (#389): giving the role hands it over. Holding one needs a membership of the group, so giving a role to someone who is not a
 * member adds the membership too.
 */
class Roles
{
    private const REPRESENTS_ONE = 'Say whom the representative speaks for: one group or one organisation.';

    public function __construct(private readonly Memberships $memberships) {}

    public function give(Contact $person, Group $group, Role $role, Contact $by, ?string $from = null, ?Group $representsGroup = null, ?Contact $representsOrganisation = null): GroupRole
    {
        return DB::transaction(function () use ($person, $group, $role, $by, $from, $representsGroup, $representsOrganisation) {
            $locked = Memberships::lockedGroup($group);
            if (! $role->fitsOn($locked)) {
                throw ValidationException::withMessages(['role' => $role->place()]);
            }
            self::checkRepresents($role, $representsGroup, $representsOrganisation);
            if ($person->isOrganisation()) {
                throw ValidationException::withMessages(['contact_id' => 'An organisation joins no group.']);
            }
            $from = Dates::from($from);

            $membership = GroupMembership::open()->where('contact_id', $person->id)->where('group_id', $locked->id)->lockForUpdate()->first();
            $held = GroupRole::open()->where('contact_id', $person->id)->where('group_id', $locked->id)->where('role', $role->value)
                ->where('represents_group_id', $representsGroup?->id)->where('represents_contact_id', $representsOrganisation?->id)
                ->lockForUpdate()->exists();
            if ($held) {
                throw ValidationException::withMessages(['role' => 'They hold this role already.']);
            }
            if ($role === Role::Convenor) {
                self::handOverConvenor($locked, $person, $from, $by);
            }
            if ($membership?->state !== MembershipState::Current) {
                $this->memberships->add($person, $locked, $by, $from);
            } elseif ($membership->from_date->toDateString() > $from) {
                throw ValidationException::withMessages(['from' => 'The start cannot be before they joined the group.']);
            }

            $given = new GroupRole;
            $given->contact_id = $person->id;
            $given->group_id = $locked->id;
            $given->role = $role;
            $given->represents_group_id = $representsGroup?->id;
            $given->represents_contact_id = $representsOrganisation?->id;
            $given->from_date = $from;
            $given->save();
            if ($representsGroup !== null) {
                $this->joinRepresented($person, $representsGroup, $by, $from);
            }

            return $given;
        }, 3);
    }

    /**
     * A representative belongs to the group they speak for (#456): from the day the role starts, or the day after
     * they last left the group when that is later. One who is in it already stays as they
     * are. Ending the role leaves this membership.
     */
    private function joinRepresented(Contact $person, Group $group, Contact $by, string $from): void
    {
        $locked = Memberships::lockedGroup($group);
        $open = GroupMembership::open()->where('contact_id', $person->id)->where('group_id', $locked->id)->lockForUpdate()->first();
        if ($open?->state === MembershipState::Current) {
            return;
        }
        $left = GroupMembership::current()->where('contact_id', $person->id)->where('group_id', $locked->id)
            ->where('state', MembershipState::Current->value)->where('until_date', '>=', $from)->orderByDesc('until_date')->lockForUpdate()->first();
        if ($left?->until_date !== null) {
            $from = CarbonImmutable::parse($left->until_date)->addDay()->toDateString();
            if ($from > BendDate::todayString()) {
                throw ValidationException::withMessages(['represents' => "They left {$locked->label()} today, so they can join it again from tomorrow. Give the role then."]);
            }
        }
        $this->memberships->add($person, $locked, $by, $from);
    }

    /**
     * Ends the role on $until, its last day (today when none is given). The membership stays, except on the
     * committee, whose members are its role holders: the last of a person's roles there ends their membership too.
     */
    public function end(GroupRole $role, Contact $by, ?string $until = null): void
    {
        DB::transaction(function () use ($role, $by, $until) {
            Group::query()->whereKey($role->group_id)->lockForUpdate()->first(['id']);
            $fresh = GroupRole::query()->lockForUpdate()->findOrFail($role->id);
            if ($fresh->withdrawn_at !== null) {
                throw ValidationException::withMessages(['role' => 'This role was withdrawn.']);
            }
            if ($fresh->until_date !== null) {
                throw ValidationException::withMessages(['role' => 'This role has already ended.']);
            }
            $until = Dates::until($until, $fresh->from_date->toDateString());
            $fresh->endOn($until, $by->id);
            self::leaveCommitteeWithLastRole($fresh, $until);
            $role->setRawAttributes($fresh->getAttributes(), true);
        }, 3);
    }

    /** Steps down as the group's convenor, today, and stays a member (#460). The committee's seats end through an officer. */
    public function stepDown(Contact $person, Group $group, Contact $by): void
    {
        DB::transaction(function () use ($person, $group, $by) {
            Group::query()->whereKey($group->id)->lockForUpdate()->first(['id']);
            $role = GroupRole::open()->where('contact_id', $person->id)->where('group_id', $group->id)
                ->where('role', Role::Convenor->value)->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['role' => 'This person does not convene the group now.']);
            $this->end($role, $by);
        }, 3);
    }

    /**
     * Withdraws a role given by mistake, with a reason: it then never counted, on any day. The membership stays,
     * except on the committee, where the last of a person's roles going ends their membership today.
     */
    public function withdraw(GroupRole $role, string $reason): void
    {
        DB::transaction(function () use ($role, $reason) {
            Group::query()->whereKey($role->group_id)->lockForUpdate()->first(['id']);
            $fresh = GroupRole::query()->lockForUpdate()->findOrFail($role->id);
            if ($fresh->withdrawn_at !== null) {
                throw ValidationException::withMessages(['role' => 'This role was withdrawn.']);
            }
            $fresh->withdraw($reason);
            self::leaveCommitteeWithLastRole($fresh, null);
            $role->setRawAttributes($fresh->getAttributes(), true);
        }, 3);
    }

    /**
     * A group has one convenor (#389): the one in place, or due to stay past the new start, stops the day before
     * $from. One who began on $from itself is withdrawn as replaced that day, so a pick can be corrected; one who
     * began later is refused, as the new start would come before theirs. Their membership stays either way.
     */
    private static function handOverConvenor(Group $group, Contact $person, string $from, Contact $by): void
    {
        $dayBefore = CarbonImmutable::parse($from)->subDay()->toDateString();
        $current = GroupRole::query()->whereNull('withdrawn_at')->where('group_id', $group->id)->where('role', Role::Convenor->value)
            ->where('contact_id', '!=', $person->id)
            ->where(fn ($q) => $q->whereNull('until_date')->orWhere('until_date', '>=', $from))
            ->with('contact')->lockForUpdate()->get();
        foreach ($current as $old) {
            $began = $old->from_date->toDateString();
            if ($began > $from) {
                throw ValidationException::withMessages(['from' => "{$old->contact->getAttribute('name')} has been convenor since {$old->from_date->format('j M Y')}. The new convenor starts on that day or later."]);
            }
            if ($began === $from) {
                $old->withdraw("Replaced as convenor by {$person->getAttribute('name')} on the day it began");
            } else {
                $old->endOn($dayBefore, $by->id);
            }
        }
    }

    /**
     * On the committee a person is a member while they hold a role there (#387). Once $role ends on $until (or is
     * withdrawn: today) and no other of their roles there runs past that day, their membership ends that day too.
     * The group is locked by the caller's transaction.
     */
    private static function leaveCommitteeWithLastRole(GroupRole $role, ?string $until): void
    {
        if (Group::query()->whereKey($role->group_id)->where('kind', 'committee')->doesntExist()) {
            return;
        }
        $membership = GroupMembership::open()->where('contact_id', $role->contact_id)->where('group_id', $role->group_id)
            ->where('state', MembershipState::Current->value)->whereNull('until_date')->lockForUpdate()->first();
        if ($membership === null) {
            return;
        }
        $until ??= Dates::until(null, $membership->from_date->toDateString());
        $stillHeld = GroupRole::query()->whereNull('withdrawn_at')->whereKeyNot($role->id)
            ->where('contact_id', $role->contact_id)->where('group_id', $role->group_id)
            ->where(fn ($q) => $q->whereNull('until_date')->orWhere('until_date', '>', $until))->exists();
        if (! $stillHeld) {
            $membership->endOn($until);
        }
    }

    /** A representative speaks for one focus group or team, or one organisation; no other role speaks for anyone. */
    private static function checkRepresents(Role $role, ?Group $group, ?Contact $organisation): void
    {
        if ($role !== Role::Representative) {
            if ($group !== null || $organisation !== null) {
                throw ValidationException::withMessages(['represents' => 'Only a representative speaks for a group or an organisation.']);
            }

            return;
        }
        if (($group === null) === ($organisation === null)) {
            throw ValidationException::withMessages(['represents' => self::REPRESENTS_ONE]);
        }
        if ($group !== null && $group->isCommittee()) {
            throw ValidationException::withMessages(['represents' => 'A representative speaks for a focus group or a team.']);
        }
        if ($group !== null && ! Groups::isCurrent($group)) {
            throw ValidationException::withMessages(['represents' => 'The group they would speak for is withdrawn.']);
        }
        if ($organisation !== null && ! $organisation->isOrganisation()) {
            throw ValidationException::withMessages(['represents' => 'A representative speaks for a group or an organisation, not a person.']);
        }
    }
}
