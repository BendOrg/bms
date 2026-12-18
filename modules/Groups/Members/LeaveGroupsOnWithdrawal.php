<?php

namespace Modules\Groups\Members;

use Modules\Core\Events\ContactWithdrawn;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;

/**
 * A withdrawn contact leaves Bend's groups too. Core announces the withdrawal (ContactWithdrawn) and the
 * Groups module listens, so a contact withdrawn anywhere loses its memberships and roles in the same
 * transaction. A withdrawn contact was entered by mistake, so its records are withdrawn, ended ones too,
 * rather than ended: they never counted (#367).
 */
class LeaveGroupsOnWithdrawal
{
    public function handle(ContactWithdrawn $event): void
    {
        $reason = "Person withdrawn: {$event->reason}";
        $memberships = GroupMembership::current()->where('contact_id', $event->contact->id)->orderBy('id')->lockForUpdate()->get();
        $roles = GroupRole::current()->where('contact_id', $event->contact->id)->orderBy('id')->lockForUpdate()->get();
        foreach ($roles as $role) {
            $role->withdraw($reason);
        }
        foreach ($memberships as $membership) {
            $membership->withdraw($reason);
        }
    }
}
