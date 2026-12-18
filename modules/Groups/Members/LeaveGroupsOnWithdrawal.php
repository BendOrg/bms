<?php

namespace Modules\Groups\Members;

use Modules\Core\Events\ContactWithdrawn;

/**
 * A withdrawn contact leaves Bend's groups too. Core announces the withdrawal (ContactWithdrawn) and the
 * Groups module listens, so a contact withdrawn anywhere loses its memberships in the same transaction.
 */
class LeaveGroupsOnWithdrawal
{
    public function handle(ContactWithdrawn $event): void
    {
        foreach (GroupMemberships::relation($event->contact)->get() as $membership) {
            $membership->withdraw("Person withdrawn: {$event->reason}");
        }
    }
}
