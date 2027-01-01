<?php

namespace Modules\WorkHours\Models;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\Concerns\AuditsChanges;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Seeders\SeedGuard;
use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\WorkHoursServiceProvider;

/**
 * A minted work-hours period and the policy version it runs under. Never changed or withdrawn.
 */
class WhPeriod extends Model
{
    use AuditsChanges;

    protected $table = 'wh_periods';

    protected string $auditModule = WorkHoursServiceProvider::KEY;

    protected static function booted(): void
    {
        static::updating(function (self $period) {
            if (self::$correcting > 0 && array_diff(array_keys($period->getDirty()), ['policy_version_id', 'updated_at']) === []) {
                return;
            }
            throw new LogicException('A work-hours period is never changed.');
        });
        // The periods kept for the request hold the version they ran under.
        static::updated(fn () => PolicySettings::forget());
    }

    private static int $correcting = 0;

    /**
     * Runs $write with stored periods allowed to move to another policy version. Only for the one-off conversion of
     * staging's import (#454), and never on production.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public static function correctingVersions(Closure $write): mixed
    {
        SeedGuard::refuseProduction();
        self::$correcting++;
        try {
            return $write();
        } finally {
            self::$correcting--;
        }
    }

    protected function casts(): array
    {
        return [
            'starts_on' => 'date:Y-m-d',
            'ends_on' => 'date:Y-m-d',
        ];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(PolicyVersion::class, 'policy_version_id');
    }

    public function auditSummary(string $action): string
    {
        return "Work-hours period {$this->starts_on?->toDateString()} to {$this->ends_on?->toDateString()} ".($action === 'update' ? 'put under another policy version' : 'minted');
    }
}
