<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Register\Database\Factories\PolicySignatureFactory;
use Modules\Register\RegisterServiceProvider;

/**
 * One signature of one version of a policy. Never edited: a signature entered by mistake is withdrawn
 * with a reason (RecordsAudit brings the withdrawal).
 */
class PolicySignature extends Model
{
    use HasFactory, RecordsAudit;

    protected $table = 'policy_signatures';

    protected string $auditModule = RegisterServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    protected static function newFactory(): PolicySignatureFactory
    {
        return PolicySignatureFactory::new();
    }

    protected static function booted(): void
    {
        static::updating(function (self $signature) {
            $allowed = ['withdrawn_at', 'withdrawn_by', 'withdrawal_reason', 'updated_at'];
            if (array_diff(array_keys($signature->getDirty()), $allowed) !== []) {
                throw new LogicException('A signature is never edited; it is withdrawn with a reason.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'signed_on' => 'date',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(PolicyVersion::class, 'policy_version_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function auditSummary(string $action): string
    {
        return "Signature #{$this->getKey()} of policy version #{$this->policy_version_id} {$action}d";
    }
}
