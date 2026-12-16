<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Core\Audit\AuditTrailIsAppendOnly;
use Modules\Core\Models\Concerns\RefusesBulkWrites;

/**
 * One entry in the audit trail. Only AuditTrail::record() creates entries;
 * an entry that exists can never be saved again or deleted.
 *
 * Personal text sits in AuditPersonal rows, and the summary and values hold
 * {slot} in its place: text(), beforeShown(), afterShown() and actorShown()
 * put it back, or "Removed person N" once the person is removed.
 *
 * @property int $id
 * @property int $seq
 * @property Carbon $happened_at
 * @property int|null $user_id
 * @property string $module
 * @property string $action
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property string $summary
 * @property array<array-key, mixed>|null $before_values
 * @property array<array-key, mixed>|null $after_values
 * @property string|null $personal_digest
 * @property string $prev_hash
 * @property string $row_hash
 */
class AuditEntry extends Model
{
    use RefusesBulkWrites;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'happened_at' => 'datetime',
            'user_id' => 'integer',
            'subject_id' => 'integer',
            'before_values' => 'array',
            'after_values' => 'array',
        ];
    }

    /** @return HasMany<AuditPersonal, $this> */
    public function personal(): HasMany
    {
        return $this->hasMany(AuditPersonal::class, 'audit_entry_id');
    }

    /** The summary as people read it, with the personal text put back. */
    public function text(): string
    {
        return strtr($this->summary, $this->placeholders());
    }

    /** @return array<array-key, mixed>|null */
    public function beforeShown(): ?array
    {
        return $this->shownValues($this->before_values);
    }

    /** @return array<array-key, mixed>|null */
    public function afterShown(): ?array
    {
        return $this->shownValues($this->after_values);
    }

    /** Who acted, by the name they had then; null when BMS did. */
    public function actorShown(): ?string
    {
        return $this->personalShown('actor_name');
    }

    /** The text of one slot as the trail shows it; null when the entry has no such slot. */
    public function personalShown(string $slot): ?string
    {
        return $this->personalTexts()->firstWhere('slot', $slot)?->shown();
    }

    /**
     * The entry's personal texts: those a page eager-loaded (with('personal')), else read now for this
     * one entry, as a test or a single entry's check reads them.
     *
     * @return Collection<int, AuditPersonal>
     */
    private function personalTexts(): Collection
    {
        return $this->loadMissing('personal')->personal;
    }

    /** @return array<string, string> */
    private function placeholders(): array
    {
        $map = [];
        foreach ($this->personalTexts() as $text) {
            $map['{'.$text->slot.'}'] = $text->shown();
        }

        return $map;
    }

    /**
     * @param  array<array-key, mixed>|null  $values
     * @return array<array-key, mixed>|null
     */
    private function shownValues(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }
        $map = $this->placeholders();
        array_walk_recursive($values, function (mixed &$value) use ($map) {
            if (is_string($value) && isset($map[$value])) {
                $value = $map[$value];
            }
        });

        return $values;
    }

    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw AuditTrailIsAppendOnly::make();
        }

        return parent::save($options);
    }

    public function delete(): ?bool
    {
        throw AuditTrailIsAppendOnly::make();
    }

    /**
     * Covers increment(), decrement() and their Quietly variants.
     */
    protected function incrementOrDecrement($column, $amount, $extra, $method)
    {
        throw AuditTrailIsAppendOnly::make();
    }

    /**
     * Covers incrementEach(), decrementEach() and their Quietly variants.
     */
    protected function incrementOrDecrementEach(array $columns, array $extra, string $method)
    {
        throw AuditTrailIsAppendOnly::make();
    }
}
