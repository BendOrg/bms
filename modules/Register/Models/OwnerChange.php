<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Core\Models\Concerns\AuditsChanges;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Register\RegisterServiceProvider;

/**
 * One thing an owner did to the tenancies on their lot, or a resident recorded for themselves (a move-out,
 * a stay), kept for the Admin Team to check. owner_contact_id is whoever did it.
 *
 * A log, added to and checked, never withdrawn: it has no withdrawal columns, so it is audited
 * (AuditsChanges) without RecordsAudit's withdraw() and current() (#194).
 */
class OwnerChange extends Model
{
    use AuditsChanges;

    /** Kind key => label. */
    public const KINDS = [
        'moved_in' => 'Moved someone in',
        'moved_out' => 'Moved someone out',
        'withdrew' => 'Withdrew a stay or a managing agent record',
        'moved_self_out' => 'Recorded their own move-out',
        'declared_stay' => 'Recorded their own stay',
        'stay_end' => 'Changed when a stay ends',
        'invoice_payer' => "Chose who pays the lot's bills",
        'managing_agent' => 'Changed a managing agent',
        'owner_agent' => "Changed an owner's agent",
        'added_agency' => 'Added an agency',
        'edited_agency' => "Changed an agency's details",
        'looked_up' => 'Looked up an email',
        'refused' => 'Was refused a look-up',
    ];

    protected $table = 'owner_changes';

    protected string $auditModule = RegisterServiceProvider::KEY;

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
    protected array $auditSafe = ['kind'];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime'];
    }

    public static function record(Lot $lot, Contact $owner, string $kind, ?Occupancy $occupancy = null, ?Contact $person = null, ?Household $household = null): self
    {
        $change = new self;
        $change->lot_id = $lot->id;
        $change->owner_contact_id = $owner->id;
        $change->kind = $kind;
        $change->occupancy_id = $occupancy?->id;
        $change->contact_id = $person?->id;
        $change->household_id = $household?->id;
        $change->save();

        return $change;
    }

    /**
     * The first check stands; a second does nothing, even from a stale copy of the row. Nobody checks their own change (#195).
     *
     * Checking a stay a resident recorded for themselves confirms it: an officer now vouches for it, so it is
     * no longer self-declared and counts as a stay the household recorded (#180). A stay withdrawn or ended
     * before the check is left as it is. A wrong stay is withdrawn on the lot page instead.
     */
    public function markChecked(Contact $by): void
    {
        if ((int) $this->owner_contact_id === (int) $by->id) {
            throw new LogicException('A change is checked by someone other than the person who made it.');
        }
        DB::transaction(function () use ($by) {
            $row = self::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            if ($row->checked_at === null) {
                if ($row->confirmsStay()) {
                    $stay = Occupancy::current()->whereKey($row->occupancy_id)->where('self_declared', true)
                        ->notEndedBy(BendDate::todayString())->lockForUpdate()->first();
                    if ($stay !== null) {
                        $stay->self_declared = false;
                        $stay->save();
                    }
                }
                $row->checked_by = $by->id;
                $row->checked_at = now();
                $row->save();
            }
            $this->setRawAttributes($row->getAttributes(), true);
        }, 3);
    }

    /** Whether checking this change confirms a stay the resident recorded for themselves. */
    /** What the owner or resident did, in words. */
    public function kindLabel(): string
    {
        $kind = (string) $this->getAttribute('kind');

        return self::KINDS[$kind] ?? $kind;
    }

    public function confirmsStay(): bool
    {
        return $this->kind === 'declared_stay' && $this->occupancy_id !== null;
    }

    /** @param Builder<self> $query */
    public function scopeUnchecked(Builder $query): void
    {
        $query->whereNull('checked_at');
    }

    /** No names: the kind and the lot say enough. */
    public function auditSummary(string $action): string
    {
        if ($action === 'update' && $this->wasChanged('checked_at')) {
            return 'Owner change #'.$this->getKey().' checked';
        }

        return 'Owner change #'.$this->getKey().': '.$this->kind.' on lot #'.$this->lot_id;
    }

    /** @return BelongsTo<Lot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'owner_contact_id');
    }

    /** @return BelongsTo<Occupancy, $this> */
    public function occupancy(): BelongsTo
    {
        return $this->belongsTo(Occupancy::class);
    }

    /** @return BelongsTo<Household, $this> */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /** @return BelongsTo<Contact, $this> */
    public function checker(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'checked_by');
    }
}
