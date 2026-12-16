<?php

namespace Modules\Register\Api;

use Illuminate\Database\Eloquent\Collection;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;

/**
 * What other modules read about Bend's groups: the current groups and their convenors. Group itself stays
 * open to them as the target of a relation (a project belongs to a group); its memberships do not.
 */
class Groups
{
    /** @return Collection<int, Group> the current groups, with their parent, in natural order of label */
    public function current(): Collection
    {
        return Group::query()->whereNull('withdrawn_at')->with('parent')->get()
            ->sortBy(fn (Group $group) => $group->label(), SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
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
