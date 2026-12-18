<?php

namespace Modules\Groups\Roles;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Members\Dates;
use Modules\Groups\Members\Memberships;
use Modules\Groups\Members\MembershipState;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;

/**
 * Giving and ending roles (#367). A role may have any number of holders and a person any number of roles;
 * nothing is counted. Holding one needs a membership of the group, so giving a role to someone who is not a
 * member adds the membership too, accepted by whoever gave the role, and accepts a request to join that is waiting.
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
            $from = Dates::from($from, $locked);

            $membership = GroupMembership::open()->where('contact_id', $person->id)->where('group_id', $locked->id)->lockForUpdate()->first();
            $held = GroupRole::open()->where('contact_id', $person->id)->where('group_id', $locked->id)->where('role', $role->value)
                ->where('represents_group_id', $representsGroup?->id)->where('represents_contact_id', $representsOrganisation?->id)
                ->lockForUpdate()->exists();
            if ($held) {
                throw ValidationException::withMessages(['role' => 'They hold this role already.']);
            }
            if ($membership === null) {
                $this->memberships->add($person, $locked, $by, $from);
            } elseif ($membership->state === MembershipState::Requested) {
                // Giving a role to someone who has asked to join answers their request: yes.
                $this->memberships->accept($membership, $by, $from);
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

            return $given;
        }, 3);
    }

    /** Ends the role on $until, its last day (today when none is given). The membership stays. */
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
            $fresh->endOn(Dates::until($until, $fresh->from_date->toDateString()), $by->id);
            $role->setRawAttributes($fresh->getAttributes(), true);
        }, 3);
    }

    /** Withdraws a role given by mistake, with a reason: it then never counted, on any day. The membership stays. */
    public function withdraw(GroupRole $role, string $reason): void
    {
        DB::transaction(function () use ($role, $reason) {
            Group::query()->whereKey($role->group_id)->lockForUpdate()->first(['id']);
            $fresh = GroupRole::query()->lockForUpdate()->findOrFail($role->id);
            if ($fresh->withdrawn_at !== null) {
                throw ValidationException::withMessages(['role' => 'This role was withdrawn.']);
            }
            $fresh->withdraw($reason);
            $role->setRawAttributes($fresh->getAttributes(), true);
        }, 3);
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
