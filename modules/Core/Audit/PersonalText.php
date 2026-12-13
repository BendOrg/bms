<?php

namespace Modules\Core\Audit;

use Illuminate\Support\Facades\DB;

/**
 * Wipes a person's text from the audit trail. The digest stays, so every fingerprint still
 * checks; without the salt nobody can work the text back out of it. This is the only code that
 * changes audit_personal rows. The caller writes the audit entry for the removal.
 */
class PersonalText
{
    /** Clears the value and salt of every row of the contact not wiped yet; returns how many. */
    public static function wipe(int $contactId): int
    {
        return DB::table('audit_personal')
            ->where('contact_id', $contactId)
            ->whereNull('wiped_at')
            ->update(['value' => null, 'salt' => null, 'wiped_at' => now()->format(AuditTrail::DATE_FORMAT)]);
    }
}
