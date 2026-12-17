<?php

namespace Modules\Core\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Modules\Core\Audit\AuditTrail;

/**
 * Records are withdrawn with a reason, never deleted. The model's own
 * migration adds withdrawn_at, withdrawn_by and withdrawal_reason. The model
 * declares `protected string $auditModule` for the withdraw entry, and may
 * define `withdrawalSummary(string $reason): string` to word that entry itself.
 *
 * This is the withdrawal half of RecordsAudit and is used through it: the
 * refusal to delete, the module name and the $withdrawing flag are AuditsChanges'.
 *
 * @mixin Model
 */
trait NeverDeleted
{
    public function withdraw(string $reason): void
    {
        if ($this->getAttribute('withdrawn_at') !== null) {
            throw new LogicException(class_basename($this).' #'.$this->getKey().' is already withdrawn.');
        }
        if ($this->isDirty()) {
            throw new LogicException(class_basename($this).' #'.$this->getKey().' has unsaved changes; save them before withdrawing it.');
        }

        DB::transaction(function () use ($reason) {
            $this->forceFill([
                'withdrawn_at' => now(),
                'withdrawn_by' => Auth::id(),
                'withdrawal_reason' => $reason,
            ]);

            $this->withdrawing = true;
            try {
                $this->save();
            } finally {
                $this->withdrawing = false;
            }

            // The typed reason never goes into the hashed entry in clear (#165): it is a slot of the person the
            // record belongs to, wiped when they are removed, or a slot with no owner when the record belongs
            // to nobody (a lot, a group, a policy version), which can still be wiped without breaking the chain.
            // The update hook does the same with the column, which every model declares personal (#166).
            $owner = method_exists($this, 'auditPersonOwner') ? $this->auditPersonOwner() : null;
            $personal = $reason === '' ? [] : AuditTrail::typedSlot($reason, $owner);
            $shown = $personal === [] ? '' : '{reason}';
            AuditTrail::record(
                $this->auditModuleName(),
                'withdraw',
                Str::limit(method_exists($this, 'withdrawalSummary') ? $this->withdrawalSummary($shown) : class_basename($this).' #'.$this->getKey().' withdrawn: '.$shown, 255, ''),
                $this,
                ['withdrawn_at' => null, 'withdrawn_by' => null, 'withdrawal_reason' => null],
                [
                    'withdrawn_at' => $this->getRawOriginal('withdrawn_at'),
                    'withdrawn_by' => $this->getRawOriginal('withdrawn_by'),
                    'withdrawal_reason' => $shown,
                ],
                $personal,
            );
        });
    }

    /**
     * Only records that have not been withdrawn.
     *
     * @param  Builder<static>  $query
     */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('withdrawn_at'));
    }
}
