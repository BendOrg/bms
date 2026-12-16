<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Audit\AuditTrailIsAppendOnly;
use Modules\Core\Models\Concerns\RefusesBulkWrites;

/**
 * One piece of personal text of an audit entry (a name, an email, an IP address, a personal
 * before or after value). Only AuditTrail::record() creates rows, and only PersonalText::wipe()
 * changes them; anything else that saves or deletes a row throws.
 *
 * @property int $id
 * @property int $audit_entry_id
 * @property string $slot
 * @property int|null $contact_id
 * @property string|null $value
 * @property string|null $salt
 * @property string $digest
 * @property Carbon|null $wiped_at
 */
class AuditPersonal extends Model
{
    use RefusesBulkWrites;

    protected $table = 'audit_personal';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'audit_entry_id' => 'integer',
            'contact_id' => 'integer',
            'wiped_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AuditEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(AuditEntry::class, 'audit_entry_id');
    }

    /** The text as the trail shows it: the value, or who it was once the person is removed. */
    public function shown(): string
    {
        if ($this->value !== null) {
            return $this->value;
        }

        return $this->contact_id === null ? 'a removed person' : "Removed person {$this->contact_id}";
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

    protected function incrementOrDecrement($column, $amount, $extra, $method)
    {
        throw AuditTrailIsAppendOnly::make();
    }

    protected function incrementOrDecrementEach(array $columns, array $extra, string $method)
    {
        throw AuditTrailIsAppendOnly::make();
    }
}
