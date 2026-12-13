<?php

namespace Modules\Core\Audit;

use Illuminate\Database\Query\Builder;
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

    /** A person's fields that are not roll data: their slots go when the removal is confirmed (#76). */
    public const NOT_ROLL_FIELDS = ['phone', 'mobile', 'notes', 'birth_date'];

    /**
     * Clears the contact's slots that are not roll data: the before and after values of NOT_ROLL_FIELDS
     * and every IP address. The names, emails and address stay for wipe(). Returns how many rows.
     */
    public static function wipeNotRoll(int $contactId): int
    {
        $slots = ['ip'];
        foreach (['before', 'after'] as $side) {
            foreach (self::NOT_ROLL_FIELDS as $field) {
                $slots[] = "{$side}.{$field}";
            }
        }

        return DB::table('audit_personal')
            ->where('contact_id', $contactId)
            ->whereIn('slot', $slots)
            ->whereNull('wiped_at')
            ->update(['value' => null, 'salt' => null, 'wiped_at' => now()->format(AuditTrail::DATE_FORMAT)]);
    }

    /**
     * The addresses in the IP slots that belong to nobody (a failed log-in, a pause, a password request:
     * there is no actor) of entries in which the contact owns a slot, such as the email typed.
     *
     * @return list<string>
     */
    public static function ownerlessIpsBeside(int $contactId): array
    {
        return self::ownerlessIpRows($contactId)->whereNotNull('value')->distinct()->pluck('value')->map(fn ($v) => (string) $v)->all();
    }

    /** Clears the IP slots ownerlessIpsBeside() reads; returns how many rows. */
    public static function wipeOwnerlessIpsBeside(int $contactId): int
    {
        return self::ownerlessIpRows($contactId)
            ->update(['value' => null, 'salt' => null, 'wiped_at' => now()->format(AuditTrail::DATE_FORMAT)]);
    }

    private static function ownerlessIpRows(int $contactId): Builder
    {
        return DB::table('audit_personal')
            ->whereNull('contact_id')
            ->where('slot', 'ip')
            ->whereNull('wiped_at')
            ->whereIn('audit_entry_id', DB::table('audit_personal')->where('contact_id', $contactId)->select('audit_entry_id'));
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
