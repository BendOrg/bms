<?php

namespace Modules\Register\Contacts;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Contact;
use Modules\Register\Models\GroupMembership;

/** A contact's memberships of Bend's groups (not the access groups, which Core keeps). */
class GroupMemberships
{
    /**
     * The relation Register adds to Contact as memberships(): the contact's current memberships.
     *
     * @return HasMany<GroupMembership, Contact>
     */
    public static function relation(Contact $contact): HasMany
    {
        return $contact->hasMany(GroupMembership::class)->whereNull('group_memberships.withdrawn_at');
    }

    /**
     * Makes the contact's current memberships match the ticked groups. A new tick adds a member;
     * an untick withdraws the membership with the reason "Left the group". A group the
     * contact stays in is left alone, so a convenor role survives.
     *
     * @param  list<int>  $groupIds
     */
    public static function sync(Contact $contact, array $groupIds): void
    {
        DB::transaction(function () use ($contact, $groupIds) {
            $current = GroupMembership::query()->where('contact_id', $contact->id)->current()->get();

            foreach ($current as $membership) {
                if (! in_array($membership->group_id, $groupIds, true)) {
                    $membership->withdraw('Left the group');
                }
            }

            $held = $current->pluck('group_id')->all();
            foreach (array_diff($groupIds, $held) as $groupId) {
                $membership = new GroupMembership;
                $membership->contact_id = $contact->id;
                $membership->group_id = $groupId;
                $membership->save();
            }
        });
    }
}
