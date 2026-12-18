<?php

namespace Modules\Groups\Privacy;

use Modules\Core\Models\Contact;
use Modules\Core\Privacy\BasePersonalData;
use Modules\Core\Privacy\Blocker;
use Modules\Core\Privacy\ContactReference;
use Modules\Groups\GroupsServiceProvider;
use Modules\Groups\Models\GroupMembership;

/** What Bend's groups hold about a person: which groups they belong to, and which they convene. */
class GroupsPersonalData extends BasePersonalData
{
    /** Tables that record who withdrew a row. */
    private const WITHDRAWABLE = ['groups', 'group_memberships'];

    public function module(): string
    {
        return GroupsServiceProvider::KEY;
    }

    public function references(): array
    {
        $references = [
            new ContactReference('group_memberships', 'contact_id', ContactReference::KEPT),
        ];
        foreach (self::WITHDRAWABLE as $table) {
            $references[] = new ContactReference($table, 'withdrawn_by', ContactReference::ACTOR);
        }

        return $references;
    }

    public function blockers(Contact $c): array
    {
        $blockers = [];
        $convened = GroupMembership::current()->where('contact_id', $c->id)->where('group_role', 'convenor')->with('group')->get();
        foreach ($convened as $membership) {
            $blockers[] = new Blocker('convenor', 'Convenor of '.$membership->group->label(), 'Choose another convenor, or stand them down', route('groups.show', $membership->group_id, false));
        }

        return $blockers;
    }
}
