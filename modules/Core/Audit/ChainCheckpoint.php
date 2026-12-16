<?php

namespace Modules\Core\Audit;

use Illuminate\Support\Facades\Cache;

/**
 * The last entry a check of the chain found intact, and when the whole chain was last checked (#168).
 * The audit page then checks only the entries written since, so it costs the same however long the
 * trail grows; a check of the whole chain (bms:audit-check, or "Check the whole chain" on the page)
 * still reads every entry.
 *
 * It sits in the cache. A cleared cache costs one check of the whole chain, nothing more. A checkpoint
 * whose entry no longer carries its fingerprint is not trusted, and the whole chain is checked again.
 */
final class ChainCheckpoint
{
    private const KEY = 'bms.audit.chain_checkpoint';

    /** @return array{seq: int, hash: ?string, whole_at: ?string}|null */
    public static function get(): ?array
    {
        $value = Cache::get(self::KEY);

        return is_array($value) && isset($value['seq']) && is_int($value['seq']) ? $value : null;
    }

    /**
     * Notes an intact result: $whole when it covered the chain from its first entry. A broken result
     * leaves the checkpoint as it was, so every view checks again until the break is dealt with.
     */
    public static function remember(ChainResult $result, bool $whole): void
    {
        if (! $result->intact) {
            return;
        }
        $wholeAt = $whole ? now()->format(AuditTrail::DATE_FORMAT) : self::get()['whole_at'] ?? null;
        Cache::forever(self::KEY, ['seq' => $result->checked, 'hash' => $result->latestHash, 'whole_at' => $wholeAt]);
    }

    public static function forget(): void
    {
        Cache::forget(self::KEY);
    }
}
