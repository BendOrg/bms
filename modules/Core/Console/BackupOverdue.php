<?php

namespace Modules\Core\Console;

use Modules\Core\Models\AuditEntry;
use RuntimeException;

/**
 * Whether the nightly backup is overdue: no `backup` audit entry (a good nightly backup; a failed one writes
 * `backup_failed`, a deploy's own `backup_pre_deploy`) within bms.backup_warn_after_hours. The Admin pages warn
 * while it is (#236). A deploy's backup does not count, so a nightly job that never runs shows however often
 * someone deploys (#336).
 */
class BackupOverdue
{
    public static function hours(): int
    {
        $hours = config('bms.backup_warn_after_hours');
        if (! is_int($hours) || $hours < 1) {
            throw new RuntimeException('bms.backup_warn_after_hours is not set: set it in config/bms.php.');
        }

        return $hours;
    }

    public static function check(): bool
    {
        // The (module, happened_at) index keeps this to the last few hours of core entries.
        return ! AuditEntry::query()
            ->where('module', 'core')
            ->where('happened_at', '>=', now()->subHours(self::hours()))
            ->where('action', 'backup')
            ->exists();
    }
}
