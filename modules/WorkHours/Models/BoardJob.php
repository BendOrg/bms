<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Register\Models\Person;
use Modules\WorkHours\Database\Factories\BoardJobFactory;

class BoardJob extends Model
{
    use HasFactory, NeverDeleted, RecordsAudit;

    protected $table = 'wh_board_jobs';

    protected $guarded = [];

    protected string $auditModule = 'workhours';

    protected static function newFactory(): BoardJobFactory
    {
        return BoardJobFactory::new();
    }

    protected function casts(): array
    {
        return [
            'est_hours' => 'float',
            'needed_by' => 'date',
            'taken_at' => 'datetime',
            'claimed_at' => 'datetime',
            'checked_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function taker(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'taken_by_person_id');
    }

    public function claimEntry(): BelongsTo
    {
        return $this->belongsTo(Entry::class, 'claim_entry_id');
    }
}
