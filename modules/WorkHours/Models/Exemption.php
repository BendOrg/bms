<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Register\Models\Person;
use Modules\WorkHours\Database\Factories\ExemptionFactory;

class Exemption extends Model
{
    use HasFactory, NeverDeleted, RecordsAudit;

    protected $table = 'wh_exemptions';

    protected $guarded = [];

    protected string $auditModule = 'workhours';

    protected static function newFactory(): ExemptionFactory
    {
        return ExemptionFactory::new();
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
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
