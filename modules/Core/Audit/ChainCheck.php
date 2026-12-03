<?php

namespace Modules\Core\Audit;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Walks the audit trail in seq order and confirms every fingerprint.
 */
class ChainCheck
{
    public static function run(?int $fromSeq = null): ChainResult
    {
        $fromSeq = max(1, $fromSeq ?? 1);
        $expectedSeq = $fromSeq;
        $prevHash = AuditTrail::GENESIS_HASH;
        $latestHash = null;
        $checked = 0;

        if ($fromSeq > 1) {
            // Start from the fingerprint of the entry just before the range.
            $prevHash = DB::table('audit_entries')->where('seq', $fromSeq - 1)->value('row_hash');
            if ($prevHash === null) {
                return new ChainResult(false, $fromSeq, 'gap', 0, null);
            }
            $latestHash = $prevHash;
        }

        $rows = DB::table('audit_entries')
            ->where('seq', '>=', $fromSeq)
            ->lazyById(500, 'seq');

        foreach ($rows as $row) {
            $seq = (int) $row->seq;

            $reason = match (true) {
                $seq !== $expectedSeq => 'gap',
                $row->prev_hash !== $prevHash => 'prev_hash',
                ! hash_equals(self::expectedHash($row), (string) $row->row_hash) => 'row_hash',
                default => null,
            };

            if ($reason !== null) {
                return new ChainResult(false, $seq, $reason, $checked, $latestHash);
            }

            $prevHash = $latestHash = $row->row_hash;
            $expectedSeq++;
            $checked++;
        }

        return new ChainResult(true, null, null, $checked, $latestHash);
    }

    /**
     * The anchor check: is this fingerprint (for example one noted in the
     * minutes) still in the trail?
     */
    public static function contains(string $fingerprint): bool
    {
        return DB::table('audit_entries')
            ->where('row_hash', strtolower(trim($fingerprint)))
            ->exists();
    }

    private static function expectedHash(object $row): string
    {
        return AuditTrail::fingerprint(
            (string) $row->prev_hash,
            (int) $row->seq,
            Carbon::parse((string) $row->happened_at)->format(AuditTrail::DATE_FORMAT),
            $row->user_id === null ? null : (int) $row->user_id,
            $row->ip,
            (string) $row->module,
            (string) $row->action,
            $row->subject_type,
            $row->subject_id === null ? null : (int) $row->subject_id,
            (string) $row->summary,
            self::decode($row->before_values),
            self::decode($row->after_values),
        );
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function decode(?string $json): ?array
    {
        if ($json === null) {
            return null;
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : null;
    }
}
