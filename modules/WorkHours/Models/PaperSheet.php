<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Database\Factories\PaperSheetFactory;
use Modules\WorkHours\WorkHoursServiceProvider;

class PaperSheet extends Model
{
    use HasFactory, NeverDeleted, RecordsAudit;

    protected $table = 'wh_paper_sheets';

    protected string $auditModule = WorkHoursServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['difference_reason', 'scan_path', 'withdrawal_reason'];

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
    protected array $auditSafe = ['ref'];

    /** Set while the files are wiped on a removal, so the entry says why the path went. */
    public bool $removedWithPersonalData = false;

    protected static function newFactory(): PaperSheetFactory
    {
        return PaperSheetFactory::new();
    }

    protected function casts(): array
    {
        return [
            'received_date' => 'date',
            'hours_on_sheet' => 'float',
            'checked_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }

    public function auditSummary(string $action): string
    {
        return $this->removedWithPersonalData ? 'Paper sheet #'.$this->getKey().' removed with personal data' : class_basename($this).' #'.$this->getKey().' '.($action === 'create' ? 'created' : 'changed');
    }
}
