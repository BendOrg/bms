<?php

namespace Modules\Core\Audit;

/**
 * The outcome of a ChainCheck run.
 *
 * $reason is 'gap' (a seq is missing), 'prev_hash' (an entry does not follow
 * on from the one before) or 'row_hash' (an entry's content was changed).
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
}
