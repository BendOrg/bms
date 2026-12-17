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
 * $from is the first entry the check read: 1 for the whole chain, later when the audit page checked
 * only the entries written since the last check (#168). $checked counts the whole chain either way.
 */
final class ChainResult
{
    public function __construct(
        public readonly bool $intact,
        public readonly ?int $brokenAtSeq,
        public readonly ?string $reason,
        public readonly int $checked,
        public readonly ?string $latestHash,
        public readonly int $from = 1,
    ) {}

    /** Whether the check read every entry from the first, so an intact result speaks for the whole chain. */
    public function whole(): bool
    {
        return $this->from <= 1;
    }

    /**
     * One line for the page, the CSV download and the console: intact with its count, or where and why it
     * broke. "Chain intact" only when the check read the whole chain; otherwise it says which entries it read.
     */
    public function line(): string
    {
        if ($this->intact) {
            $fingerprint = 'latest fingerprint '.($this->latestHash ?? 'none');
            if ($this->whole()) {
                return "Chain intact ({$this->checked} ".($this->checked === 1 ? 'entry' : 'entries').", {$fingerprint})";
            }
            if ($this->from > $this->checked) {
                return "No entries written since the last check ({$this->checked} ".($this->checked === 1 ? 'entry' : 'entries')." in all, {$fingerprint})";
            }

            return "Entries {$this->from} to {$this->checked} (written since the last check) intact, {$fingerprint}";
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
