<?php

namespace Modules\Core\Audit;

use Illuminate\Support\Facades\DB;

/**
 * The last entry a check of the chain found intact, and when the whole chain was last checked and
 * with what result (#168). The audit page then checks only the entries written since, so it costs the
 * same however long the trail grows; a check of the whole chain (bms:audit-check, or "Check the whole
 * chain" on the page) still reads every entry, and never starts from the checkpoint.
 *
 * It is one row of audit_checkpoint, not the cache, so clearing the cache does not lose when the whole
 * chain was last checked. The row is not audited: it is derived from the trail and can be worked out
 * again from it at any time, and auditing it would add an entry (and take the trail's lock) every time
 * someone merely opens the audit page. It cannot hide a change to the trail for long: a checkpoint
 * whose entry no longer carries its fingerprint is not trusted, a check of the whole chain ignores it,
 * and while the last check of the whole chain found a break, the page checks the whole chain each time.
 */
final class ChainCheckpoint
{
    private const TABLE = 'audit_checkpoint';

    /** @return array{seq: int, hash: string}|null the last entry found intact, null when none is noted */
    public static function get(): ?array
    {
        $row = DB::table(self::TABLE)->where('id', 1)->first(['verified_seq', 'verified_hash']);
        if ($row === null || $row->verified_seq === null || $row->verified_hash === null) {
            return null;
        }

        return ['seq' => (int) $row->verified_seq, 'hash' => (string) $row->verified_hash];
    }

    /** @return array{at: string, intact: bool, line: string}|null the last check of the whole chain, null when there was none */
    public static function whole(): ?array
    {
        $row = DB::table(self::TABLE)->where('id', 1)->first(['whole_checked_at', 'whole_intact', 'whole_result']);
        if ($row === null || $row->whole_checked_at === null) {
            return null;
        }

        return ['at' => (string) $row->whole_checked_at, 'intact' => (bool) $row->whole_intact, 'line' => (string) $row->whole_result];
    }

    /**
     * Notes a result. An intact one moves the checkpoint to its last entry; a broken one leaves the
     * checkpoint as it was, so every view checks again until the break is dealt with. A check of the
     * whole chain ($whole) is noted with its time and result either way.
     */
    public static function remember(ChainResult $result, bool $whole): void
    {
        $values = [];
        if ($result->intact && $result->latestHash !== null) {
            $values += ['verified_seq' => $result->checked, 'verified_hash' => $result->latestHash];
        }
        if ($whole) {
            $values += ['whole_checked_at' => now()->format(AuditTrail::DATE_FORMAT), 'whole_intact' => $result->intact, 'whole_result' => mb_substr($result->line(), 0, 255)];
        }
        if ($values !== []) {
            DB::table(self::TABLE)->updateOrInsert(['id' => 1], $values);
        }
    }
}
