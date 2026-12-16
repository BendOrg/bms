<?php

namespace Modules\Register\Contacts;

use Modules\Core\Events\ContactWithdrawn;
use Modules\Register\Register\GroupMemberships;

/**
 * A withdrawn contact leaves Bend's groups too. Core announces the withdrawal (ContactWithdrawn) and the
 * register listens, so a contact withdrawn anywhere loses its memberships in the same transaction.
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
