<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Register\Database\Factories\LotOwnerFactory;

class LotOwner extends Model
{
    /** @use HasFactory<LotOwnerFactory> */
    use HasFactory, RecordsAudit {
        RecordsAudit::auditSummary as private defaultAuditSummary;
    }

    protected $table = 'lot_owners';

    protected $guarded = [];

    protected string $auditModule = 'register';

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    protected static function newFactory(): LotOwnerFactory
    {
        return LotOwnerFactory::new();
    }

    protected static function booted(): void
    {
        static::saving(function (self $owner) {
            if ($owner->owned_to !== null && $owner->owned_to->lt($owner->owned_from)) {
                throw new InvalidArgumentException('Ownership cannot end before it starts.');
            }

            // The first current owner entered for a lot gets the invoices.
            if (! $owner->exists && $owner->isCurrentOwnership() && ! $owner->receives_invoice
                && ! self::currentOwnersOf($owner->lot_id)->where('receives_invoice', true)->exists()) {
                $owner->receives_invoice = true;
            }
        });

        // When the ticked owner stops being a current owner and others remain, the tick passes on.
        static::saved(function (self $owner) {
            if (! $owner->receives_invoice || $owner->isCurrentOwnership()
                || ! ($owner->wasChanged('owned_to') || $owner->wasChanged('withdrawn_at'))) {
                return;
            }

            $next = self::currentOwnersOf($owner->lot_id)->where('id', '!=', $owner->id)
                ->orderBy('owned_from')->orderBy('id')->first();
            if ($next === null) {
                return;
            }

            DB::transaction(function () use ($owner, $next) {
                // A separate instance, so the withdrawal's own save does not hide this change from the trail.
                $previous = self::findOrFail($owner->id);
                $previous->receives_invoice = false;
                $previous->save();

                self::moveInvoiceTickTo($next);
            });
            $owner->setAttribute('receives_invoice', false);
            $owner->syncOriginalAttribute('receives_invoice');
        });
    }

    /** Owners of the lot now: not withdrawn, not ended. @return \Illuminate\Database\Eloquent\Builder<self> */
    public static function currentOwnersOf(int $lotId)
    {
        return self::current()->where('lot_id', $lotId)->whereNull('owned_to');
    }

    public function isCurrentOwnership(): bool
    {
        return $this->withdrawn_at === null && $this->owned_to === null;
    }

    /** Invoices for the lot go to this owner: the tick is cleared on the lot's other current owners, each change audited. */
    public static function moveInvoiceTickTo(self $owner): void
    {
        DB::transaction(function () use ($owner) {
            $others = self::currentOwnersOf($owner->lot_id)->where('id', '!=', $owner->id)
                ->where('receives_invoice', true)->lockForUpdate()->get();
            foreach ($others as $other) {
                $other->receives_invoice = false;
                $other->save();
            }
            if (! $owner->receives_invoice) {
                $owner->receives_invoice = true;
                $owner->save();
            }
        });
    }

    /** A change to the agent alone says so; the old and new agency are in the entry's before and after values. */
    public function auditSummary(string $action): string
    {
        if ($action === 'update' && array_keys(array_diff_key($this->getChanges(), ['updated_at' => 1])) === ['agent_contact_id']) {
            return 'Agent changed for lot owner #'.$this->getKey();
        }

        return $this->defaultAuditSummary($action);
    }

    protected function casts(): array
    {
        return [
            'owned_from' => 'date',
            'owned_to' => 'date',
            'receives_invoice' => 'boolean',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Lot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** The agency that receives notices for this owner, if any. @return BelongsTo<Contact, $this> */
    public function agency(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'agent_contact_id');
    }
}
