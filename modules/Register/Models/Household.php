<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Support\BendDate;
use Modules\Register\Database\Factories\HouseholdFactory;
use Modules\Register\RegisterServiceProvider;
use Modules\Register\Signatures\PolicySignatures;

class Household extends Model
{
    /** @use HasFactory<HouseholdFactory> */
    use HasFactory, RecordsAudit;

    protected $table = 'households';

    protected string $auditModule = RegisterServiceProvider::KEY;

    /** Typed text, kept in slots of nobody (auditPersonOwner() is null), never hashed in clear (#165, #166). */
    protected array $auditPersonal = ['label', 'withdrawal_reason'];

    /** The household form's fields. */
    protected $fillable = ['label', 'pays_electricity'];

    protected static function newFactory(): HouseholdFactory
    {
        return HouseholdFactory::new();
    }

    protected function casts(): array
    {
        return [
            'pays_electricity' => 'boolean',
            // Unused since 16 Dec 2026: hours belong to people, so no household is switched off. Kept, not dropped.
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

    /** @return HasMany<HouseholdAgent, $this> */
    public function agents(): HasMany
    {
        return $this->hasMany(HouseholdAgent::class)->whereNull('household_agents.withdrawn_at');
    }

    /**
     * The managing agent in force on a day (Y-m-d): the latest unwithdrawn record applying from then or
     * earlier. Null when there is none; its agency is null when the record says "no managing agent".
     * Uses the loaded relation when it was eager-loaded.
     */
    public function agentOn(string $ymd): ?HouseholdAgent
    {
        return $this->agents
            ->filter(fn (HouseholdAgent $a) => $a->applies_from->toDateString() <= $ymd)
            ->sortBy(fn (HouseholdAgent $a) => [$a->applies_from->toDateString(), $a->id])
            ->last();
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
     * The bill recipient's signature of the Electricity Agreement version in force on the day (default today),
     * if given. When the bills move to someone else, they sign anew.
     */
    public function agreementInForce(?string $ymd = null): ?PolicySignature
    {
        $payer = $this->billRecipient();
        $policy = PolicySignatures::findElectricityAgreement();

        return $payer === null || $policy === null ? null : PolicySignatures::signature(
            $policy,
            $payer->contact_id,
            $this->id,
            $ymd ?? BendDate::todayString(),
        );
    }

    /** The record belongs to no person: its typed text goes into slots with no owner (#165). */
    public function auditPersonOwner(): ?int
    {
        return null;
    }
}
