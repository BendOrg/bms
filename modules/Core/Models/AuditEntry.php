<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Core\Audit\AuditTrailIsAppendOnly;

/**
 * One entry in the audit trail. Only AuditTrail::record() creates entries;
 * an entry that exists can never be saved again or deleted.
 *
 * @property int $id
 * @property int $seq
 * @property Carbon $happened_at
 * @property int|null $user_id
 * @property string|null $ip
 * @property string $module
 * @property string $action
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property string $summary
 * @property array<array-key, mixed>|null $before_values
 * @property array<array-key, mixed>|null $after_values
 * @property string $prev_hash
 * @property string $row_hash
 */
class AuditEntry extends Model
{
    public $timestamps = false;

    protected $guarded = [];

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
