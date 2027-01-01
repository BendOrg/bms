<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Database\Factories\EntryQuestionFactory;
use Modules\WorkHours\WorkHoursServiceProvider;

/**
 * A question about a possible double, and the answer of the person who did the work (#452). It is open until it is
 * answered or its entry is accepted or withdrawn; meanwhile the entry's hours count as recorded. A corrected entry
 * is withdrawn and recorded again, and replacement_entry_id names the new one.
 */
class EntryQuestion extends Model
{
    /** @use HasFactory<EntryQuestionFactory> */
    use HasFactory, NeverDeleted, RecordsAudit;

    protected $table = 'wh_entry_questions';

    protected string $auditModule = WorkHoursServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['question', 'answer', 'withdrawal_reason'];

    protected static function newFactory(): EntryQuestionFactory
    {
        return EntryQuestionFactory::new();
    }

    /** @return BelongsTo<Entry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function askedBy(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'asked_by');
    }

    /** @return BelongsTo<Contact, $this> */
    public function answeredBy(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'answered_by');
    }

    /**
     * Waiting for an answer: not answered, and its entry neither accepted nor withdrawn.
     *
     * @param  Builder<EntryQuestion>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('withdrawn_at')->whereNull('answered_at')
            ->whereHas('entry', fn (Builder $entry) => $entry->whereNull('withdrawn_at')->whereNull('double_kept_by'));
    }

    /** The question and the answer are about the hours of the person who worked. */
    public function auditPersonOwner(): ?int
    {
        return $this->entry?->auditPersonOwner();
    }

    protected function casts(): array
    {
        return [
            'answered_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }
}
