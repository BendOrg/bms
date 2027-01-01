<?php

namespace Modules\Groups\Members;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;

/**
 * A contact's memberships of Bend's groups (not the access groups, which Core keeps): what the register's
 * contact pages read, statically, and the sync its edit page calls on an instance from the container.
 */
class GroupMemberships
{
    public function __construct(private readonly Memberships $memberships) {}

    /**
     * The relation Groups adds to Contact as memberships(): the contact's memberships current today, a
     * membership that ends today among them.
     *
     * @return HasMany<GroupMembership, Contact>
     */
    public static function relation(Contact $contact): HasMany
    {
        return $contact->hasMany(GroupMembership::class)->currentOn(BendDate::today());
    }

    /**
     * The groups the contact is in and has not left: what a list of groups shows ticked. A membership that
     * ends today is left already, so saving the list again does not add it back.
     *
     * @return list<int>
     */
    public static function groupIds(Contact $contact): array
    {
        return GroupMembership::open()->where('contact_id', $contact->id)->where('state', MembershipState::Current->value)
            ->orderBy('group_id')->pluck('group_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * The contact's memberships they have not left, by group id.
     *
     * @return array<int, GroupMembership>
     */
    public static function byGroup(Contact $contact): array
    {
        return GroupMembership::open()->where('contact_id', $contact->id)->where('state', MembershipState::Current->value)
            ->get()->keyBy('group_id')->all();
    }

    /**
     * What a page with Join buttons needs about the user: the groups they are in, and those where a role keeps them
     * from leaving. Null for who joins nothing: a leaving user, and the read-only auditor (#417, #460).
     *
     * @return array{memberships: array<int, GroupMembership>, roleGroups: list<int>}|null
     */
    public static function joining(?Contact $user): ?array
    {
        return $user !== null && Gate::forUser($user)->allows('edit-my-details') && ! $user->isLeavingUser() && $user->withdrawn_at === null
            ? ['memberships' => self::byGroup($user), 'roleGroups' => self::roleGroupIds($user)]
            : null;
    }

    /**
     * The groups where the contact holds a role, today or open: they leave those only when the role is ended first.
     *
     * @return list<int>
     */
    public static function roleGroupIds(Contact $contact): array
    {
        return GroupRole::query()->where('contact_id', $contact->id)
            ->where(fn ($q) => $q->currentOn(BendDate::today())->orWhere(fn ($open) => $open->open()))
            ->distinct()->orderBy('group_id')->pluck('group_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Makes the groups the contact is in match the ticked ones, through Memberships: a new tick adds a current
     * membership from today; an untick ends the
     * membership today, and the person's roles in that group with it (which Memberships leaves to someone who
     * may end roles). A group the contact stays in is left alone, so its roles stay. The committee is never a
     * tick: one is on it by holding a seat, so its memberships are left alone and a tick for it is ignored.
     *
     * @param  list<int>  $groupIds
     */
    public function sync(Contact $contact, array $groupIds, Contact $by): void
    {
        $memberships = $this->memberships;
        DB::transaction(function () use ($contact, $groupIds, $by, $memberships) {
            $committees = Group::query()->where('kind', 'committee')->pluck('id')->map(fn ($id) => (int) $id)->all();
            $groupIds = array_values(array_diff($groupIds, $committees));
            $open = GroupMembership::open()->where('contact_id', $contact->id)->whereNotIn('group_id', $committees)->get();
            $current = $open->where('state', MembershipState::Current);

            foreach ($current as $membership) {
                if (! in_array($membership->group_id, $groupIds, true)) {
                    $memberships->end($membership, $by);
                }
            }

            $held = $current->pluck('group_id')->all();
            foreach (array_diff($groupIds, $held) as $groupId) {
                $memberships->add($contact, Group::query()->findOrFail($groupId), $by);
            }
        }, 3);
    }
}
