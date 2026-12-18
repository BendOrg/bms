<?php

namespace Modules\Groups\Privacy;

use Modules\Core\Models\Contact;
use Modules\Core\Privacy\BasePersonalData;
use Modules\Core\Privacy\Blocker;
use Modules\Core\Privacy\ContactReference;
use Modules\Core\Support\BendDate;
use Modules\Groups\GroupsServiceProvider;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;

/** What Bend's groups hold about a person: which groups they belong to, and the roles they hold in them. */
class GroupsPersonalData extends BasePersonalData
{
    /** Tables that record who withdrew a row. */
    private const WITHDRAWABLE = ['groups', 'group_memberships', 'group_roles'];

    public function module(): string
    {
        return GroupsServiceProvider::KEY;
    }

    public function references(): array
    {
        $references = [
            new ContactReference('group_memberships', 'contact_id', ContactReference::KEPT),
            new ContactReference('group_memberships', 'accepted_by', ContactReference::ACTOR),
            new ContactReference('group_roles', 'contact_id', ContactReference::KEPT),
            // The organisation a representative speaks for, such as the housing manager.
            new ContactReference('group_roles', 'represents_contact_id', ContactReference::KEPT),
            new ContactReference('group_roles', 'ended_by', ContactReference::ACTOR),
        ];
        foreach (self::WITHDRAWABLE as $table) {
            $references[] = new ContactReference($table, 'withdrawn_by', ContactReference::ACTOR);
        }

        return $references;
    }

    /** A role held today stops the removal until another holds it or it ends. */
    public function blockers(Contact $c): array
    {
        $blockers = [];
        $held = GroupRole::currentOn(BendDate::today())->where('contact_id', $c->id)->with('group.parent')->orderBy('id')->get();
        foreach ($held as $role) {
            $where = $role->role === Role::Representative ? ' on ' : ' of ';
            $blockers[] = new Blocker($role->role->value, $role->role->label().$where.$role->group->label(), 'Give the role to someone else, or end it', route('groups.show', $role->group_id, false));
        }

        return $blockers;
    }
}
