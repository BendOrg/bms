<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Database\Factories\OrgDealFactory;
use Modules\WorkHours\WorkHoursServiceProvider;

/**
 * An organisation's choice, from a date, to make up a shortfall in any of its lots' households from the
 * hours other households of its lots did over (#408). The row in force on a day is the current one with the
 * latest from_date on or before it; a no switches pooling off again. Never edited, withdrawn with a reason.
 */
class OrgDeal extends Model
{
    /** @use HasFactory<OrgDealFactory> */
    use HasFactory, NeverDeleted, RecordsAudit;

    protected $table = 'wh_org_deals';

    protected string $auditModule = WorkHoursServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['notes', 'withdrawal_reason'];

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
    protected array $auditSafe = ['decision_ref'];

    protected static function newFactory(): OrgDealFactory
    {
        return OrgDealFactory::new();
    }

    /** @param  Builder<OrgDeal>  $query */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('withdrawn_at');
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    protected function casts(): array
    {
        return [
            'from_date' => 'date',
            'pools' => 'boolean',
            'withdrawn_at' => 'datetime',
        ];
    }
}
