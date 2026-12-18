<?php

namespace Modules\Groups\Api;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;

/**
 * What other modules read about Bend's groups: the current groups and their convenors. Group itself stays
 * open to them as the target of a relation (a project belongs to a group) and as what this class hands out;
 * they never query it themselves (#132). A person's memberships are read and set through
 * Members\GroupMemberships, which the register's contact pages and leavers job use (#365).
 */
class Groups
{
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

    /** The current group with the id, or null (none, or withdrawn). */
    public function find(int $id): ?Group
    {
        return self::onlyCurrent(Group::query())->find($id);
    }

    /**
     * Locks the group's row until the transaction ends, so two writers that hang records off one group take
     * turns (#210). Call it inside the transaction.
     */
    public function lock(Group $group): void
    {
        Group::query()->whereKey($group->id)->lockForUpdate()->first(['id']);
    }

    /** @return list<int> the contacts who currently convene the group */
    public function convenorIds(Group $group): array
    {
        return GroupMembership::query()
            ->where('group_id', $group->id)
            ->where('group_role', 'convenor')
            ->whereNull('withdrawn_at')
            ->pluck('contact_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Whether the contact currently convenes the group (a current convenor membership; the contact's own state is the caller's). */
    public function convenes(int $contactId, Group $group): bool
    {
        return GroupMembership::query()
            ->where('contact_id', $contactId)
            ->where('group_id', $group->id)
            ->where('group_role', 'convenor')
            ->whereNull('withdrawn_at')
            ->exists();
    }
}
