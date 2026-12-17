<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Access\LoginKind;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

/**
 * The way back in when every system admin is gone: someone with SSH makes an existing, active log-in a
 * system admin. It is the only way to do this without a system admin, so it writes an audit entry that
 * says it was done from the server.
 */
class MakeSystemAdmin extends Command
{
    protected $signature = 'bms:make-system-admin {email : The email of an existing, active log-in}';

    protected $description = 'Make an existing log-in a system admin (recovery when every system admin is gone)';

    public function handle(): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));

        // The log-in with this email, through the index on login_email, else any contact with it, for the
        // message. The columns compare without regard to case (#163).
        $contact = Contact::current()->where('login_email', $email)->first()
            ?? Contact::current()->where('email', $email)->first();
        if ($contact === null) {
            $this->error("No contact has the email {$email}.");

            return self::FAILURE;
        }
        if ($contact->isOrganisation()) {
            $this->error("{$contact->name} is an organisation, and an organisation has no log-in.");

            return self::FAILURE;
        }
        if (! $contact->hasLogin()) {
            $this->error("{$contact->name} has no log-in. Give one on the Contacts page first.");

            return self::FAILURE;
        }
        if ($contact->isLeavingUser()) {
            $this->error("{$contact->name} is a leaving user, and a leaving user cannot be a system admin.");

            return self::FAILURE;
        }
        if (! $contact->active) {
            $this->error("{$contact->name}'s log-in is switched off. Switch it on first.");

            return self::FAILURE;
        }
        if (($reader = AccessGroup::readOnlyGroupOf($contact)) !== null) {
            $this->error(Contact::readOnlyAdminRefusal($contact, $reader).' Take them out of it on its access group page first.');

            return self::FAILURE;
        }
        if ($contact->isSystemAdmin()) {
            $this->info("{$contact->name} is already a system admin.");

            return self::SUCCESS;
        }

        DB::transaction(function () use ($contact) {
            $fresh = Contact::query()->lockForUpdate()->findOrFail($contact->id);
            $old = $fresh->login;
            $fresh->login = LoginKind::SystemAdmin;
            $fresh->save();
            AuditTrail::record('core', 'login_change',
                "{$fresh->auditRef()}'s log-in was changed from {$old->label()} to ".LoginKind::SystemAdmin->label().' from the server (bms:make-system-admin).',
                $fresh, ['login' => $old->value], ['login' => LoginKind::SystemAdmin->value]);
        });

        $this->info("{$contact->name} is a system admin.");

        return self::SUCCESS;
    }
}
