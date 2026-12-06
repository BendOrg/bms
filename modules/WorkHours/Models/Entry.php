<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Database\Factories\EntryFactory;

class Entry extends Model
{
    use HasFactory, NeverDeleted, RecordsAudit;

    protected $table = 'wh_entries';

    protected $guarded = [];

    protected string $auditModule = 'workhours';

    protected static function newFactory(): EntryFactory
    {
        return EntryFactory::new();
    }

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'hours' => 'float',
            'count_in_period' => 'date',
            'double_kept_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'worker_contact_id');
    }

    public function creditTo(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'credit_contact_id');
    }

    public function paperSheet(): BelongsTo
    {
        return $this->belongsTo(PaperSheet::class);
    }
}
