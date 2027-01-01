<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Register\Database\Factories\LotOwnerFactory;
use Modules\Register\RegisterServiceProvider;

class LotOwner extends Model
{
    /** @use HasFactory<LotOwnerFactory> */
    use HasFactory, RecordsAudit {
        RecordsAudit::auditSummary as private defaultAuditSummary;
    }

    protected $table = 'lot_owners';

    protected string $auditModule = RegisterServiceProvider::KEY;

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

            // The first owner of the lot on the new ownership's first day gets the invoices: a buyer entered
            // ahead of settlement takes them from that day, while the seller keeps them until then (#182).
            if (! $owner->exists && $owner->withdrawn_at === null && $owner->owned_to === null && ! $owner->receives_invoice
                && ! self::current()->where('lot_id', $owner->lot_id)->owningOn($owner->owned_from->toDateString())
                    ->where('receives_invoice', true)->exists()) {
                $owner->receives_invoice = true;
            }
        });

        // When the ticked owner stops owning today and others own the lot today, the tick passes on.
        // When the ticked owner's ownership ends and others own the lot, the tick passes to the longest-standing.
        // A sole owner's ended row keeps its tick: it says who received the invoices while they owned the
        // lot. Every reader asks only an ownership running on the day it looks at (isOwningOn, owningOn,
        // currentOwnersOf), so an ended row's tick names nobody now (#191). A bill made keeps its own recipient.
        static::saved(function (self $owner) {
            if (! $owner->receives_invoice || $owner->isCurrentOwnership()
                || ! ($owner->wasChanged('owned_to') || $owner->wasChanged('withdrawn_at'))) {
                return;
            }

            // Nothing passes when an owner of today holds the tick already: a buyer entered ahead is withdrawn while the seller still has it.
            $next = self::currentOwnersOf($owner->lot_id)->where('id', '!=', $owner->id)
                ->orderBy('owned_from')->orderBy('id')->first();
            if ($next === null || self::currentOwnersOf($owner->lot_id)->where('id', '!=', $owner->id)->where('receives_invoice', true)->exists()) {
                return;
            }

            DB::transaction(function () use ($owner, $next) {
                // A separate instance, so the withdrawal's own save does not hide this change from the trail.
                $previous = self::findOrFail($owner->id);
                $previous->receives_invoice = false;
                $previous->invoice_chosen_at = null;
                $previous->save();

                self::moveInvoiceTickTo($next);
            });
            $owner->setAttribute('receives_invoice', false);
            $owner->syncOriginalAttribute('receives_invoice');
        });
    }

    /**
     * The one definition of owning a lot on a day: owned from that day or before, and not yet ended
     * (owned_to is the first day no longer owner). Withdrawn rows are left to current().
     *
     * @param  Builder<self>  $query
     */
    public function scopeOwningOn(Builder $query, string $day): void
    {
        $query->where('owned_from', '<=', $day)->notEndedBy($day);
    }

    /**
     * Ownerships that have not ended by the day (owned_to is the first day no longer owner): owning then,
     * or due to start later. hasNotEndedBy() is the same rule for one row.
     *
     * @param  Builder<self>  $query
     */
    public function scopeNotEndedBy(Builder $query, string $day): void
    {
        $query->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('owned_to'))->orWhere($this->qualifyColumn('owned_to'), '>', $day));
    }

    /**
     * Owning on some day from $from to $to (both inclusive): owned from $to or before, and not ended by $from.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOwningBetween(Builder $query, string $from, string $to): void
    {
        $query->where('owned_from', '<=', $to)->notEndedBy($from);
    }

    /** owningOn() for one row. */
    public function isOwningOn(string $day): bool
    {
        return $this->owned_from->toDateString() <= $day
            && ($this->owned_to === null || $this->owned_to->toDateString() > $day);
    }

    /** An ownership that has not ended by the day: owning then, or due to start later. */
    public function hasNotEndedBy(string $day): bool
    {
        return $this->owned_to === null || $this->owned_to->toDateString() > $day;
    }

    /** Owners of the lot today: not withdrawn, owning on today's date. @return Builder<self> */
    public static function currentOwnersOf(int $lotId)
    {
        return self::current()->where('lot_id', $lotId)->owningOn(self::today());
    }

    /** Not withdrawn and owning the lot today. */
    public function isCurrentOwnership(): bool
    {
        return $this->withdrawn_at === null && $this->isOwningOn(self::today());
    }

    public static function today(): string
    {
        return BendDate::todayString();
    }

    /**
     * Invoices for the lot go to this owner: the tick is cleared on the lot's other current owners, each change audited.
     * $chosen says a person chose them, or confirmed the owner BMS had ticked by itself (#475).
     */
    public static function moveInvoiceTickTo(self $owner, bool $chosen = false): void
    {
        DB::transaction(function () use ($owner, $chosen) {
            $others = self::currentOwnersOf($owner->lot_id)->where('id', '!=', $owner->id)
                ->where('receives_invoice', true)->lockForUpdate()->get();
            foreach ($others as $other) {
                $other->receives_invoice = false;
                $other->invoice_chosen_at = null;
                $other->save();
            }
            $owner->receives_invoice = true;
            if ($chosen && $owner->invoice_chosen_at === null) {
                $owner->invoice_chosen_at = now();
            }
            if ($owner->isDirty()) {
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
            'invoice_chosen_at' => 'datetime',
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
