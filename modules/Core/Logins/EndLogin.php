<?php

namespace Modules\Core\Logins;

use Illuminate\Support\Facades\DB;
use Modules\Core\Access\LoginKind;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;

/**
 * A system admin ends someone's log-in: the kind becomes None, which also ends their sessions, and they leave
 * every access group. The caller checks that the actor is a system admin and not the contact. Withdrawing a
 * contact and removing a person's data end the log-in in their own steps.
 */
final class EndLogin
{
    /**
     * @param  string  $why  ends the audit entry's sentence, such as " to make the contact an organisation"
     *
     * @throws LastSystemAdmin when no system admin would be left
     */
    public function __invoke(Contact $contact, Contact $actor, string $why = ''): void
    {
        DB::transaction(function () use ($contact, $actor, $why) {
            // The system admins' rows first, then the contact's: the order every guarded path uses, so
            // two system admins changing each other wait for one another instead of deadlocking.
            $admins = LastSystemAdmin::lockAdmins();
            $fresh = Contact::current()->lockForUpdate()->findOrFail($contact->id);
            if (! $fresh->hasLogin()) {
                return;
            }
            /** @var LoginKind $old */
            $old = $fresh->getAttribute('login');
            if ($fresh->isSystemAdmin()) {
                LastSystemAdmin::guard($fresh, $admins);
            }
            $fresh->forceFill(['login' => LoginKind::None])->save();
            AuditTrail::record('core', 'login_change', "{$actor->auditRef()} ended {$fresh->auditRef()}'s log-in ({$old->label()}){$why}.", $fresh,
                ['login' => $old->value], ['login' => LoginKind::None->value]);
            $fresh->leaveAccessGroups('The log-in was ended', $actor);
        });
        $contact->refresh();
    }
}
