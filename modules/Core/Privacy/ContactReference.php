<?php

namespace Modules\Core\Privacy;

use InvalidArgumentException;

/**
 * A database column that points at a contact. When the contact is removed these rows stay, pointing at
 * the de-identified contact: `kept` for records about the person, `actor` for the `*_by` columns that
 * say who did something.
 */
final class ContactReference
{
    public const KEPT = 'kept';

    public const ACTOR = 'actor';

    public function __construct(
        public readonly string $table,
        public readonly string $column,
        public readonly string $kind,
    ) {
        if (! in_array($kind, [self::KEPT, self::ACTOR], true)) {
            throw new InvalidArgumentException("A contact reference is 'kept' or 'actor', not '{$kind}'.");
        }
    }

    public function key(): string
    {
        return "{$this->table}.{$this->column}";
    }
}
