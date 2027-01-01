<?php

namespace Modules\Core\Access;

use Illuminate\Database\Eloquent\Collection;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupAbility;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\Contact;

/**
 * What a contact may do through access groups. Bound as scoped (#147): abilities are read once per
 * request for each contact, and a change to ticks or memberships calls forget().
 */
class Access
{
    /** @var array<int, list<string>> */
    private array $cache = [];

    /** @var array<int, ?AccessGroup> */
    private array $groups = [];

    /** @var array<int, list<string>> by group */
    private array $ofGroup = [];

    /** @return list<string> Current ticks of current groups the contact is a current member of. */
    public function abilitiesOf(Contact $contact): array
    {
        return $this->cache[$contact->id] ??= AccessGroupAbility::query()
            ->current()
            ->whereIn('access_group_id', $this->groupIdsOf($contact))
            ->distinct()
            ->orderBy('ability')
            ->pluck('ability')
            ->all();
    }

    /** A group that is not withdrawn. */
    public function currentGroup(int $id): ?AccessGroup
    {
        return array_key_exists($id, $this->groups) ? $this->groups[$id] : $this->groups[$id] = AccessGroup::query()->current()->find($id);
    }

    /** @return list<string> the group's current ticks */
    public function abilitiesOfGroup(AccessGroup $group): array
    {
        return $this->ofGroup[$group->id] ??= $group->abilities()->orderBy('ability')->pluck('ability')->all();
    }

    /**
     * Current members of current groups that have the ability ticked. System admins are not added here.
     *
     * @return Collection<int, Contact>
     */
    public function holders(string $ability): Collection
    {
        $groups = AccessGroup::query()->current()
            ->whereIn('id', AccessGroupAbility::query()->current()->where('ability', $ability)->select('access_group_id'))
            ->select('id');

        return Contact::query()
            ->whereNull('withdrawn_at')
            ->whereIn('id', AccessGroupMember::query()->current()->whereIn('access_group_id', $groups)->select('contact_id'))
            ->get();
    }

    public function forget(?Contact $contact = null): void
    {
        if ($contact === null) {
            $this->cache = $this->groups = $this->ofGroup = [];

            return;
        }
        unset($this->cache[$contact->id]);
    }

    /** @return list<int> */
    private function groupIdsOf(Contact $contact): array
    {
        return AccessGroup::query()
            ->current()
            ->whereIn('id', AccessGroupMember::query()->current()->where('contact_id', $contact->id)->select('access_group_id'))
            ->pluck('id')
            ->all();
    }
}
