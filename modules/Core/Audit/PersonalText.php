<?php

namespace Modules\Core\Audit;

use Illuminate\Support\Facades\DB;
use Modules\Core\Models\IpBlock;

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

    /**
     * Clears the addresses in the entries of IP blocks, which belong to nobody, for the given addresses
     * of a removed person. Only IpBlock entries are touched; returns how many rows.
     *
     * @param  list<string>  $addresses
     */
    public static function wipeIpBlockAddresses(array $addresses): int
    {
        if ($addresses === []) {
            return 0;
        }

        return DB::table('audit_personal')
            ->whereNull('contact_id')
            ->whereNull('wiped_at')
            ->whereIn('value', $addresses)
            ->whereIn('audit_entry_id', DB::table('audit_entries')->where('subject_type', (new IpBlock)->getMorphClass())->select('id'))
            ->update(['value' => null, 'salt' => null, 'wiped_at' => now()->format(AuditTrail::DATE_FORMAT)]);
    }
}
