<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Register\Database\Factories\LotFactory;
use Modules\Register\RegisterServiceProvider;

class Lot extends Model
{
    /** @use HasFactory<LotFactory> */
    use HasFactory, RecordsAudit;

    protected $table = 'lots';

    protected string $auditModule = RegisterServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['notes', 'withdrawal_reason'];

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
    protected array $auditSafe = ['lot_no'];

    /** The lot form's fields. */
    protected $fillable = ['lot_no', 'unit_entitlement', 'households_count', 'notes'];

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

    /**
     * A lot's notes belong to no one person. They are still kept in slots, out of the fingerprinted entry,
     * so a note that names someone can be wiped later without breaking the chain.
     */
    public function auditPersonOwner(): ?int
    {
        return null;
    }
}
