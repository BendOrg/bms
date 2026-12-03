<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Register\Database\Factories\ElectricityAgreementFactory;

class ElectricityAgreement extends Model
{
    /** @use HasFactory<ElectricityAgreementFactory> */
    use HasFactory, RecordsAudit;

    protected $table = 'electricity_agreements';

    protected $guarded = [];

    protected string $auditModule = 'register';

    protected static function newFactory(): ElectricityAgreementFactory
    {
        return ElectricityAgreementFactory::new();
    }

    protected function casts(): array
    {
        return [
            'signed_on' => 'date',
            'info_pack_given_on' => 'date',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Household, $this> */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }
}
