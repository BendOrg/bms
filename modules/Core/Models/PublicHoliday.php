<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\Core\Models\Concerns\RecordsAudit;

/**
 * One public holiday. Lines are never edited or deleted: a wrong line is
 * withdrawn with a reason.
 *
 * @property int $id
 * @property Carbon $holiday_date
 * @property string $name
 * @property string|null $note
 * @property Carbon|null $withdrawn_at
 * @property int|null $withdrawn_by
 * @property string|null $withdrawal_reason
 */
class PublicHoliday extends Model
{
    use RecordsAudit;

    protected string $auditModule = 'core';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(function (self $line) {
            $allowed = ['withdrawn_at', 'withdrawn_by', 'withdrawal_reason', 'updated_at'];
            if (! $line->withdrawing || array_diff(array_keys($line->getDirty()), $allowed) !== []) {
                throw new \LogicException('Public holiday lines are never edited; withdraw and add a new line');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'holiday_date' => 'date:Y-m-d',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function auditSummary(string $action): string
    {
        return Str::limit("Public holiday {$this->name} on {$this->holiday_date->toDateString()} ({$action}).", 255, '');
    }
}
