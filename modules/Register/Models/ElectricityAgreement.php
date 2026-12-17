<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Register\Database\Factories\ElectricityAgreementFactory;
use Modules\Register\RegisterServiceProvider;

/**
 * Today this row only keeps "info pack given on" for a household. Signatures live in policy_signatures;
 * the version, signer and signed-on columns are from before that and are no longer written.
 */
class ElectricityAgreement extends Model
{
    /** @use HasFactory<ElectricityAgreementFactory> */
    use HasFactory, RecordsAudit;

    protected $table = 'electricity_agreements';

    protected string $auditModule = RegisterServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
    protected array $auditSafe = ['version'];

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

    /**
     * The resident who signed it: whoever received the household's bills. Null for an agreement
     * recorded before signers were kept.
     *
     * @return BelongsTo<Contact, $this>
     */
    public function signer(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }
}
