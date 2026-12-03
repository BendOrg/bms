<?php

namespace Modules\Core\Audit;

use LogicException;

/**
 * Thrown when code tries to change or remove an audit entry.
 */
class AuditTrailIsAppendOnly extends LogicException
{
    public static function make(): self
    {
        return new self('Audit entries are only ever added: they cannot be changed or deleted.');
    }
}
