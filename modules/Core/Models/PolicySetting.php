<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Concerns\RecordsAudit;

/**
 * One dated line of a policy setting. Lines are never edited or deleted: a
 * change is a new line, a wrong line is withdrawn with a reason.
 *
 * @property int $id
 * @property string $setting_key
 * @property string $value
 * @property Carbon $effective_from
 * @property string $decision_ref
 * @property int|null $created_by
 * @property Carbon|null $withdrawn_at
 * @property int|null $withdrawn_by
 * @property string|null $withdrawal_reason
 */
class PolicySetting extends Model
{
    use RecordsAudit;

    protected string $auditModule = 'core';

    /** Text columns that go into the trail as they are: codes, and names and notes of the organisation's own records (#166). */
    protected array $auditSafe = ['setting_key', 'value', 'decision_ref', 'withdrawal_reason'];

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(function (self $line) {
            $allowed = ['withdrawn_at', 'withdrawn_by', 'withdrawal_reason', 'updated_at'];
            if (! $line->withdrawing || array_diff(array_keys($line->getDirty()), $allowed) !== []) {
                throw new \LogicException('Policy setting lines are never edited; withdraw and add a new line');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'effective_from' => 'date:Y-m-d',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function auditSummary(string $action): string
    {
        return Str::limit("Policy setting {$this->setting_key} = '".AuditTrail::freeText((string) $this->value)."' from {$this->effective_from->toDateString()} ({$action}).", 255, '');
    }
}
