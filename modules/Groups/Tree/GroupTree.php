<?php

namespace Modules\Groups\Tree;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Groups\Api\GroupWithdrawalChecks;
use Modules\Groups\Members\MembershipState;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;

/**
 * The shape of Bend's groups (#366): the Coordination Committee is the one root, focus groups sit under it,
 * teams sit under it or under a focus group, and nothing sits under a team. Every change to the tree goes
 * through here, each in one short transaction that locks the parent row before it checks anything, so two
 * requests at once cannot both pass a check. Nothing is deleted; a group is withdrawn with a reason.
 */
class GroupTree
{
    private const NAME_TAKEN = 'Another current group there already has that name.';

    private const ONE_COMMITTEE = 'There is already a Coordination Committee.';

    private const FOCUS_GROUP_PLACE = 'A focus group sits under the Coordination Committee.';

    private const TEAM_PLACE = 'A team sits under the Coordination Committee or a focus group.';

    public function add(string $kind, string $name, ?int $parentId): Group
    {
        return $this->keepingTheRulesInTheDatabase(fn () => DB::transaction(function () use ($kind, $name, $parentId) {
            $parent = $parentId === null ? null : $this->lockedParent($parentId);
            $this->checkPlace($kind, $parent);
            $name = $this->uniqueName($name, $parentId, null);

            $group = new Group;
            $group->kind = $kind;
            $group->name = $name;
            $group->parent_id = $parentId;
            $group->save();

            return $group;
        }, 3));
    }

    public function rename(Group $group, string $name): Group
    {
        return $this->keepingTheRulesInTheDatabase(fn () => DB::transaction(function () use ($group, $name) {
            $fresh = Group::current()->lockForUpdate()->findOrFail($group->id);
            // An instance save, so the audit entry keeps the old and the new name.
            $fresh->name = $this->uniqueName($name, $fresh->parent_id, $fresh->id);
            $fresh->save();

            return $fresh;
        }, 3));
    }

    /** Moves a team under the committee or another focus group. Its projects and tasks point at the team, so they go with it. */
    public function move(Group $team, int $parentId): Group
    {
        return $this->keepingTheRulesInTheDatabase(fn () => DB::transaction(function () use ($team, $parentId) {
            $parent = $this->lockedParent($parentId);
            $fresh = Group::current()->lockForUpdate()->findOrFail($team->id);
            if ($fresh->kind !== 'team') {
                throw ValidationException::withMessages(['parent_id' => 'Only a team can move.']);
            }
            $this->checkPlace('team', $parent);
            if ($fresh->parent_id !== $parentId) {
                $fresh->name = $this->uniqueName($fresh->name, $parentId, $fresh->id);
                $fresh->parent_id = $parentId;
                $fresh->save();
            }

            return $fresh;
        }, 3));
    }

    /**
     * Withdraws the group with a reason; its memberships and roles end that day, ended by $by. Refused for the
     * committee, while a group within it is still current, or while another module still has something open
     * under it (GroupWithdrawalChecks, #326).
     */
    public function withdraw(Group $group, string $reason, Contact $by): void
    {
        DB::transaction(function () use ($group, $reason, $by) {
            $fresh = Group::current()->lockForUpdate()->findOrFail($group->id);
            if ($fresh->isCommittee()) {
                throw ValidationException::withMessages(['reason' => 'The Coordination Committee cannot be withdrawn.']);
            }
            if ($fresh->children()->exists()) {
                throw ValidationException::withMessages(['reason' => 'Groups within this one are still current. Withdraw them first.']);
            }
            if (($problem = app(GroupWithdrawalChecks::class)->problemWith($fresh)) !== null) {
                throw ValidationException::withMessages(['reason' => $problem]);
            }
            $this->endEverythingIn($fresh, $by);
            $fresh->withdraw($reason);
            $group->setRawAttributes($fresh->getAttributes(), true);
        }, 3);
    }

    /**
     * A withdrawn group's memberships and roles end today, and so do the roles that speak for it on the
     * committee; the requests still waiting on it are withdrawn (#367). The memberships are locked before
     * the roles, as everywhere else.
     */
    private function endEverythingIn(Group $group, Contact $by): void
    {
        $today = BendDate::todayString();
        $memberships = GroupMembership::open()->where('group_id', $group->id)->orderBy('id')->lockForUpdate()->get();
        $roles = GroupRole::open()
            ->where(fn ($q) => $q->where('group_id', $group->id)->orWhere('represents_group_id', $group->id))
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($roles as $role) {
            $role->endOn($today, $by->id);
        }
        foreach ($memberships as $membership) {
            if ($membership->state === MembershipState::Requested) {
                $membership->withdraw('The group was withdrawn');
            } else {
                $membership->endOn($today);
            }
        }
    }

    /** The parent, current and locked; a group that is not current is not on offer. */
    private function lockedParent(int $parentId): Group
    {
        return Group::current()->lockForUpdate()->find($parentId)
            ?? throw ValidationException::withMessages(['parent_id' => 'Choose a current group from the list, or none.']);
    }

    /** Whether a group of this kind may sit under this parent (null for the top). */
    private function checkPlace(string $kind, ?Group $parent): void
    {
        $message = match ($kind) {
            'committee' => $parent === null ? null : 'The Coordination Committee sits at the top.',
            'focus_group' => $parent?->isCommittee() ? null : self::FOCUS_GROUP_PLACE,
            'team' => $parent !== null && ($parent->isCommittee() || $parent->kind === 'focus_group') ? null : self::TEAM_PLACE,
            default => throw ValidationException::withMessages(['kind' => 'Say whether it is a focus group, a team or a committee.']),
        };
        if ($message !== null) {
            throw ValidationException::withMessages(['parent_id' => $message]);
        }
        if ($kind === 'committee' && Group::current()->where('kind', 'committee')->exists()) {
            throw ValidationException::withMessages(['parent_id' => self::ONE_COMMITTEE]);
        }
    }

    /** The trimmed name, refused when another current group beside it already has it. */
    private function uniqueName(string $name, ?int $parentId, ?int $ignore): string
    {
        $name = trim($name);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Give the group a name.']);
        }
        $taken = Group::current()->where('name', $name)
            ->when($parentId === null, fn ($q) => $q->whereNull('parent_id'), fn ($q) => $q->where('parent_id', $parentId))
            ->when($ignore !== null, fn ($q) => $q->whereKeyNot($ignore))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => self::NAME_TAKEN]);
        }

        return $name;
    }

    /**
     * Two requests at once can both pass the checks above, as the top has no parent row to lock; the unique
     * keys on the groups table then refuse the second, with the same message (#193, #366).
     *
     * @template T
     *
     * @param  callable(): T  $save
     * @return T
     */
    private function keepingTheRulesInTheDatabase(callable $save): mixed
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), 'current_committee_key')) {
                throw ValidationException::withMessages(['parent_id' => self::ONE_COMMITTEE]);
            }
            throw ValidationException::withMessages(['name' => self::NAME_TAKEN]);
        }
    }
}
