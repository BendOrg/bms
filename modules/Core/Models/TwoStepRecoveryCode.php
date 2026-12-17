<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\CoreServiceProvider;
use Modules\Core\Models\Concerns\RecordsAudit;

/** A one-time recovery code, kept only as a hash. Never edited, except used_at; withdrawn with a reason. */
class TwoStepRecoveryCode extends Model
{
    use RecordsAudit;

    protected $table = 'two_step_recovery_codes';

    protected string $auditModule = CoreServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    protected array $auditHidden = ['code_hash'];

    protected $hidden = ['code_hash'];

    protected static function booted(): void
    {
        static::updating(function (self $row) {
            $dirty = array_keys($row->getDirty());
            $withdrawal = ['withdrawn_at', 'withdrawn_by', 'withdrawal_reason', 'updated_at'];
            $used = ['used_at', 'updated_at'];
            $ok = $row->withdrawing ? array_diff($dirty, $withdrawal) === [] : array_diff($dirty, $used) === [];
            if (! $ok) {
                throw new LogicException('A recovery code is never edited; withdraw it instead.');
            }
        });
    }

    protected function casts(): array
    {
        return ['used_at' => 'datetime', 'withdrawn_at' => 'datetime'];
    }

    public function login(): BelongsTo
    {
        return $this->belongsTo(TwoStepLogin::class, 'two_step_login_id');
    }

    public function markUsed(): void
    {
        $this->used_at = now();
        $this->save();
    }

    public function auditPersonOwner(): ?int
    {
        $login = $this->loadMissing('login')->login;

        return $login?->contact_id === null ? null : (int) $login->contact_id;
    }

    public function auditSummary(string $action): string
    {
        $contact = $this->auditPersonOwner();

        return $action === 'update'
            ? "{contact:{$contact}} used a recovery code; {$this->loadMissing('login')->login->codesLeft()} left."
            : "Recovery code made for {contact:{$contact}}.";
    }
}
