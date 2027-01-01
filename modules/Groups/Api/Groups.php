<?php

namespace Modules\Groups\Api;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Groups\Members\Memberships;
use Modules\Groups\Members\MembershipState;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
use Modules\Groups\Tree\GroupTree;

/**
 * What other modules read about Bend's groups: the current groups, their members and convenors, and the end of
 * a leaver's memberships and roles. "Current" for a membership or role means current today (#367). Group itself stays
 * open to them as the target of a relation (a project belongs to a group) and as what this class hands out;
 * they never query it themselves (#132). A person's memberships are read and set through
 * Members\GroupMemberships, which the register's contact pages use (#365).
 */
class Groups
{
    private const BEGAN_AFTER = 'Began after they left Bend';

    /**
     * Narrows a query on groups to the current ones (not withdrawn), for a relation's whereHas:
     * `->whereHas('project.group', Groups::onlyCurrent(...))`.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $groups
     * @return Builder<TModel>
     */
    public static function onlyCurrent(Builder $groups): Builder
    {
        return $groups->whereNull($groups->getModel()->qualifyColumn('withdrawn_at'));
    }

    /** Whether the group is current (not withdrawn). */
    public static function isCurrent(Group $group): bool
    {
        return $group->getAttribute('withdrawn_at') === null;
    }

    /** @return Collection<int, Group> the current groups, with their parent, in natural order of label */
    public function current(): Collection
    {
        return self::onlyCurrent(Group::query())->with('parent')->get()
            ->sortBy(fn (Group $group) => $group->label(), SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /** @return Collection<int, Group> the current groups in tree order (see inTreeOrder) */
    public function currentInTreeOrder(): Collection
    {
        return self::inTreeOrder(self::onlyCurrent(Group::query())->with('parent.parent')->get());
    }

    /**
     * The groups in tree order: the committee, then its own teams by name, then each focus group by name followed
     * by its teams by name. Each group's parent (and the parent's) is read through the relation.
     *
     * @param  iterable<Group>  $groups
     * @return Collection<int, Group>
     */
    public static function inTreeOrder(iterable $groups): Collection
    {
        $key = static function (Group $group): array {
            $parent = $group->parent;
            if ($parent === null) {
                return $group->isCommittee() ? [0, '', 0, ''] : [2, $group->name, 0, ''];
            }
            if ($parent->isCommittee()) {
                return $group->kind === 'team' ? [1, $group->name, 0, ''] : [2, $group->name, 0, ''];
            }

            return [2, $parent->name, 1, $group->name];
        };

        $sorted = new Collection;
        foreach ($groups as $group) {
            $sorted->push($group);
        }

        return $sorted->sort(function (Group $a, Group $b) use ($key): int {
            $x = $key($a);
            $y = $key($b);

            return ($x[0] <=> $y[0]) ?: strnatcasecmp($x[1], $y[1]) ?: ($x[2] <=> $y[2]) ?: strnatcasecmp($x[3], $y[3]);
        })->values();
    }

    /** The current group with the id, or null (none, or withdrawn). */
    public function find(int $id): ?Group
    {
        return self::onlyCurrent(Group::query())->find($id);
    }

    /**
     * The current group with that name directly under the parent (null: at the top), or null. Names are compared
     * as GroupTree and the groups table's unique key compare them, by the database's collation (case and accents
     * ignored), so a module that looks before it adds finds the group the tree would refuse to add twice.
     */
    public function childNamed(?int $parentId, string $name): ?Group
    {
        return self::onlyCurrent(Group::query())->where('name', trim($name))
            ->when($parentId === null, fn ($q) => $q->whereNull('parent_id'), fn ($q) => $q->where('parent_id', $parentId))
            ->orderBy('id')->first();
    }

    /**
     * Adds a group to the tree, under the tree's rules on where each kind may sit and on names (GroupTree), for
     * a module that builds groups of its own, such as the old BMS import (#405).
     */
    public function add(string $kind, string $name, ?int $parentId): Group
    {
        return (new GroupTree)->add($kind, $name, $parentId);
    }

    /**
     * Locks the group's row until the transaction ends, so two writers that hang records off one group take
     * turns (#210). Call it inside the transaction.
     */
    public function lock(Group $group): void
    {
        Group::query()->whereKey($group->id)->lockForUpdate()->first(['id']);
    }

    /** @return list<int> the contacts who hold a convenor role in the group today, in the order they were given it */
    public function convenorIds(Group $group): array
    {
        return GroupRole::currentOn(BendDate::today())
            ->where('group_id', $group->id)->where('role', Role::Convenor->value)
            ->orderBy('id')->pluck('contact_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** Whether the contact convenes the group today or, for a team, its focus group. */
    public function convenesOrAbove(int $contactId, Group $group): bool
    {
        if ($this->convenes($contactId, $group)) {
            return true;
        }
        $parent = $group->kind === 'team' && $group->parent_id !== null ? $this->find((int) $group->parent_id) : null;

        return $parent !== null && $parent->kind === 'focus_group' && $this->convenes($contactId, $parent);
    }

    /** Whether the contact holds a convenor role in the group today (the contact's own state is the caller's). */
    public function convenes(int $contactId, Group $group): bool
    {
        return GroupRole::currentOn(BendDate::today())
            ->where('contact_id', $contactId)->where('group_id', $group->id)->where('role', Role::Convenor->value)
            ->exists();
    }

    /**
     * Whether the editor may set a person's groups on the register's contact page: only someone who manages every
     * group's members (design, "Joining and leaving"). Who may end a role holder's membership is still checked
     * when it ends.
     */
    public function mayManageAnyMembers(Contact $editor): bool
    {
        return $editor->withdrawn_at === null && Gate::forUser($editor)->allows('manage-any-group-members');
    }

    /** Whether the contact is a current member of the group today. */
    public function isMember(int $contactId, Group $group): bool
    {
        return GroupMembership::currentOn(BendDate::today())->where('contact_id', $contactId)->where('group_id', $group->id)->exists();
    }

    /** Whether the contact was a current member of the group on the day. */
    public function isMemberOn(int $contactId, int $groupId, CarbonImmutable $day): bool
    {
        return GroupMembership::currentOn($day)->where('contact_id', $contactId)->where('group_id', $groupId)->exists();
    }

    /**
     * @return list<int> the groups the contact was a current member of on any day from $from to $to, such as the
     *                   days an hours form may still take (#394)
     */
    public function memberGroupIds(int $contactId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return GroupMembership::query()->whereNull('withdrawn_at')->where('state', MembershipState::Current->value)
            ->where('contact_id', $contactId)
            ->where('from_date', '<=', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('until_date')->orWhere('until_date', '>=', $from->toDateString()))
            ->pluck('group_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Makes the contact a member of the group on the day they worked for it (#460). $stays: they still take part at
     * Bend, so the membership goes on. Returns whether they were not a member that day before.
     */
    public function includeDay(Contact $person, int $groupId, Contact $by, CarbonImmutable $day, bool $stays): bool
    {
        return ! $this->isMemberOn($person->id, $groupId, $day)
            && (new Memberships)->includeDay($person, Group::query()->findOrFail($groupId), $by, $day->toDateString(), $stays);
    }

    /** @return list<int> the contacts who are current members of the group today, in the order they joined */
    public function memberIds(Group $group): array
    {
        return GroupMembership::currentOn(BendDate::today())->where('group_id', $group->id)
            ->orderBy('id')->pluck('contact_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Ends everything the contact holds in Bend's groups on $lastDay, the last day they were at Bend: each
     * membership and role not ended by then ends that day, one ended later included, so nothing counts past it.
     * One that began after it never counted and is withdrawn, as is a request still waiting. For the register's
     * leavers job (#367).
     *
     * @return list<int> the ids of the memberships ended or withdrawn, for the leavers report
     */
    public function endAllFor(Contact $contact, CarbonImmutable $lastDay): array
    {
        return DB::transaction(function () use ($contact, $lastDay) {
            $day = $lastDay->toDateString();
            $after = fn (Builder $q) => $q->whereNull('until_date')->orWhere('until_date', '>', $day);
            $memberships = GroupMembership::current()->where('contact_id', $contact->id)->where($after)->orderBy('id')->lockForUpdate()->get();
            $roles = GroupRole::current()->where('contact_id', $contact->id)->where($after)->orderBy('id')->lockForUpdate()->get();

            foreach ($roles as $role) {
                if ($role->from_date->toDateString() > $day) {
                    $role->withdraw(self::BEGAN_AFTER);
                } else {
                    $role->endOn($day, null);
                }
            }
            $left = [];
            foreach ($memberships as $membership) {
                if ($membership->state === MembershipState::Requested) {
                    $membership->withdraw('Left Bend while waiting');

                    continue;
                }
                if ($membership->from_date->toDateString() > $day) {
                    $membership->withdraw(self::BEGAN_AFTER);
                } else {
                    $membership->endOn($day);
                }
                $left[] = $membership->id;
            }

            return $left;
        }, 3);
    }
}
