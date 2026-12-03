<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\RecordsAudit;

/** The to-do raised when someone who lived here long term moves out. */
class FinalAccount extends Model
{
    use RecordsAudit;

    protected $table = 'final_accounts';

    protected $guarded = [];

    protected string $auditModule = 'register';

    protected function casts(): array
    {
        return [
            'raised_on' => 'date',
            'done_on' => 'date',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function occupancy(): BelongsTo
    {
        return $this->belongsTo(Occupancy::class);
    }
}
