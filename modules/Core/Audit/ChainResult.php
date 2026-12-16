<?php

namespace Modules\Core\Audit;

/**
 * The outcome of a ChainCheck run.
 *
 * $reason is 'gap' (a seq is missing), 'prev_hash' (an entry does not follow
 * on from the one before), 'row_hash' (an entry's content was changed) or
 * 'head' (audit_head does not point at the last entry, for example because
 * the last entries were removed).
 * $latestHash is the fingerprint of the last entry that checked out.
 */
final class ChainResult
{
    public function __construct(
        public readonly bool $intact,
        public readonly ?int $brokenAtSeq,
        public readonly ?string $reason,
        public readonly int $checked,
        public readonly ?string $latestHash,
    ) {}

    /** One line for the page, the CSV download and the console: intact with its count, or where and why it broke. */
    public function line(): string
    {
        if ($this->intact) {
            return "Chain intact ({$this->checked} ".($this->checked === 1 ? 'entry' : 'entries').', latest fingerprint '.($this->latestHash ?? 'none').')';
        }
        $reason = match ($this->reason) {
            'gap' => 'an entry is missing or out of order',
            'prev_hash' => 'the link to the previous entry does not match',
            'row_hash' => 'the entry was changed after it was written',
            'head' => 'the trail does not end where the record of its end says',
            default => 'unknown reason',
        };

        return ($this->brokenAtSeq === null ? 'Chain broken at the end of the trail' : "Chain broken at entry {$this->brokenAtSeq}").": {$reason}";
    }
}
