<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Register\Database\Factories\LotFactory;

class Lot extends Model
{
    /** @use HasFactory<LotFactory> */
    use HasFactory, RecordsAudit;

    protected $table = 'lots';

    protected $guarded = [];

    protected string $auditModule = 'register';

    protected static function newFactory(): LotFactory
    {
        return LotFactory::new();
    }

    protected function casts(): array
    {
        return ['withdrawn_at' => 'datetime'];
    }

    /** @return HasMany<Household, $this> */
    public function households(): HasMany
    {
        return $this->hasMany(Household::class)->whereNull('households.withdrawn_at');
    }

    /** @return HasMany<LotOwner, $this> */
    public function owners(): HasMany
    {
        return $this->hasMany(LotOwner::class)->whereNull('lot_owners.withdrawn_at');
    }
}
