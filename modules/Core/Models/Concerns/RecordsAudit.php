<?php

namespace Modules\Core\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\AuditTrail;

/**
 * Writes an audit entry for every create and update of the model.
 *
 * The model declares `protected string $auditModule` and may declare
 * `protected array $auditHidden` with attributes (passwords, tokens) that are
 * never written to the trail, and `protected array $auditMasked` with
 * attributes (birth dates) whose value is never written but whose presence is:
 * the trail records the string `set` when there is a value, `null` when not.
 *
 * @mixin Model
 */
trait RecordsAudit
{
    use NeverDeleted;

    public static function bootRecordsAudit(): void
    {
        static::created(function (self $model) {
            AuditTrail::record(
                $model->auditModuleName(),
                'create',
                $model->auditSummary('create'),
                $model,
                null,
                $model->auditable($model->getAttributes()),
            );
        });

        static::updated(function (self $model) {
            if ($model->withdrawing) {
                return;
            }

            $changes = $model->getChanges();
            if ($model->usesTimestamps() && $model->getUpdatedAtColumn() !== null) {
                unset($changes[$model->getUpdatedAtColumn()]);
            }
            if ($changes === []) {
                return;
            }

            $after = $model->auditable($changes);
            if ($after === []) {
                return;
            }

            $before = [];
            foreach (array_keys($after) as $key) {
                $before[$key] = $model->getRawOriginal($key);
            }
            $before = $model->auditable($before);

            AuditTrail::record(
                $model->auditModuleName(),
                'update',
                $model->auditSummary('update'),
                $model,
                $before,
                $after,
            );
        });
    }

    /**
     * Saves the model and its audit entry together, or neither.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        return DB::transaction(fn () => parent::save($options));
    }

    /**
     * The one-line summary for an entry. Models may override it.
     */
    public function auditSummary(string $action): string
    {
        $verb = match ($action) {
            'create' => 'created',
            'update' => 'changed',
            default => $action,
        };

        return class_basename($this).' #'.$this->getKey().' '.$verb;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected function auditable(array $values): array
    {
        $hidden = property_exists($this, 'auditHidden') ? $this->auditHidden : [];

        $masked = property_exists($this, 'auditMasked') ? $this->auditMasked : [];

        $values = Arr::except($values, $hidden);
        foreach ($masked as $key) {
            if (array_key_exists($key, $values)) {
                $values[$key] = $values[$key] === null ? null : 'set';
            }
        }

        return $values;
    }
}
