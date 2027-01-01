<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;
use Modules\Core\Models\Concerns\AuditsChanges;
use Modules\WorkHours\Obligations\Charges;
use Modules\WorkHours\WorkHoursServiceProvider;

/**
 * One shortfall line as it was billed. Written once with its period's billing mark, never changed.
 */
class PeriodBillLine extends Model
{
    use AuditsChanges;

    protected $table = 'wh_period_bill_lines';

    protected string $auditModule = WorkHoursServiceProvider::KEY;

    /** Names of the payers and of the people whose hours they pay for. */
    protected array $auditPersonal = ['payer', 'description'];

    protected array $auditSafe = ['lot_no', 'currency'];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('A billed shortfall line is never changed.');
        });
    }

    protected function casts(): array
    {
        return [
            'hours' => 'float',
            'amount' => 'float',
        ];
    }

    /** The amount as it is written, with * for the alternative currency (#467). */
    public function charge(): string
    {
        return Charges::amount($this->amount, $this->currency);
    }

    public function auditPersonOwner(): ?int
    {
        return null;
    }
}
