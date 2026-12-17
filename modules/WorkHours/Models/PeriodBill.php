<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\WorkHours\WorkHoursServiceProvider;

/**
 * A work-hours period marked billed, with the totals invoiced (#202). Never changed; withdrawn with a reason.
 */
class PeriodBill extends Model
{
    use RecordsAudit;

    protected $table = 'wh_period_bills';

    protected string $auditModule = WorkHoursServiceProvider::KEY;

    /** Typed text, kept in slots of nobody (auditPersonOwner() is null), never hashed in clear (#165, #166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    protected static function booted(): void
    {
        static::updating(function (self $bill) {
            if (array_diff(array_keys($bill->getDirty()), ['withdrawn_at', 'withdrawn_by', 'withdrawal_reason', 'updated_at']) !== []) {
                throw new LogicException('A billed period is never changed; withdraw the mark instead.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'hours' => 'float',
            'amount' => 'float',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PeriodBillLine::class)->orderBy('line_no');
    }

    public function billedBy(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'billed_by');
    }

    public function auditSummary(string $action): string
    {
        return "Work-hours period {$this->period_start?->toDateString()} marked billed";
    }

    public function withdrawalSummary(string $reason): string
    {
        return "Billing mark of work-hours period {$this->period_start?->toDateString()} withdrawn: {$reason}";
    }

    /** The record belongs to no person: its typed text goes into slots with no owner (#165). */
    public function auditPersonOwner(): ?int
    {
        return null;
    }
}
