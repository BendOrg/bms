<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Database\Factories\ExemptionFactory;
use Modules\WorkHours\WorkHoursServiceProvider;

class Exemption extends Model
{
    use HasFactory, NeverDeleted, RecordsAudit;

    protected $table = 'wh_exemptions';

    protected string $auditModule = WorkHoursServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
    protected array $auditSafe = ['decision_ref'];

    protected static function newFactory(): ExemptionFactory
    {
        return ExemptionFactory::new();
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    protected function casts(): array
    {
        return [
            'from_date' => 'date',
            'to_date' => 'date',
            'share' => 'float',
            'withdrawn_at' => 'datetime',
        ];
    }
}
