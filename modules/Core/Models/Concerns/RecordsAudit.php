<?php

namespace Modules\Core\Models\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * An audited record that is withdrawn with a reason, never edited away or deleted (CLAUDE.md rules 2, 3
 * and 10): AuditsChanges writes the trail and refuses deletes and bulk writes, NeverDeleted brings
 * withdraw() and the current() scope, which need the withdrawal columns in the model's migration.
 *
 * See AuditsChanges for what the model declares ($auditModule, $auditPersonal, $auditSafe and the rest).
 * A log-only table with no withdrawal columns uses AuditsChanges alone (#194).
 *
 * @mixin Model
 */
trait RecordsAudit
{
    use AuditsChanges, NeverDeleted;
}
