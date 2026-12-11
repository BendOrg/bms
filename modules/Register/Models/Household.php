<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Register\Database\Factories\HouseholdFactory;

class Household extends Model
{
    /** @use HasFactory<HouseholdFactory> */
    use HasFactory, RecordsAudit;

    protected $table = 'households';

    protected $guarded = [];

    protected string $auditModule = 'register';

    protected static function newFactory(): HouseholdFactory
    {
        return HouseholdFactory::new();
    }

    protected function casts(): array
    {
        return [
            'pays_electricity' => 'boolean',
            'does_work_hours' => 'boolean',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Lot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    /** @return HasMany<Occupancy, $this> */
    public function occupancies(): HasMany
    {
        return $this->hasMany(Occupancy::class)->whereNull('occupancies.withdrawn_at');
    }

    /** @return HasMany<ElectricityAgreement, $this> */
    public function electricityAgreements(): HasMany
    {
        return $this->hasMany(ElectricityAgreement::class)->whereNull('electricity_agreements.withdrawn_at');
    }

    /** The resident ticked "receives household bills", living here now; null when nobody is. */
    public function billRecipient(): ?Occupancy
    {
        return Occupancy::currentHomesIn($this->id)->where('receives_bills', true)->with('contact')->first();
    }

    /**
     * The household's agreement in force: the latest one signed by whoever receives its bills now.
     * When the bills move to someone else, they sign a new one.
     */
    public function agreementInForce(): ?ElectricityAgreement
    {
        $payer = $this->billRecipient();

        return $payer === null ? null : $this->electricityAgreements()->where('contact_id', $payer->contact_id)
            ->orderByDesc('signed_on')->orderByDesc('id')->first();
    }
}
