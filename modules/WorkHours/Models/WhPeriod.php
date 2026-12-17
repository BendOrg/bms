<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\Concerns\AuditsChanges;
use Modules\Core\Models\PolicyVersion;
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
        static::updating(function () {
            throw new LogicException('A work-hours period is never changed.');
        });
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
        return "Work-hours period {$this->starts_on?->toDateString()} to {$this->ends_on?->toDateString()} minted";
    }
}
