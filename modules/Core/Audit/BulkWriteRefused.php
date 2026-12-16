<?php

namespace Modules\Core\Audit;

use LogicException;

/**
 * Thrown when code writes to an audited table past its model events: a bulk update or delete on a
 * query, an insert or upsert, increment() on a query, or a save with the model events switched off
 * (saveQuietly, withoutEvents). Any of them would change a record and leave no audit entry (#169).
 */
class BulkWriteRefused extends LogicException
{
    public static function onQuery(string $model, string $method): self
    {
        return new self(class_basename($model)." is audited: {$method}() on a query skips the audit trail. Load the records and save each one.");
    }

    public static function eventsOff(string $model): self
    {
        return new self(class_basename($model).' is audited: it is never saved with the model events switched off (saveQuietly, withoutEvents), as that skips the audit trail.');
    }
}
