<?php

namespace Modules\Core\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Modules\Core\Audit\AuditTrail;

/**
 * Writes an audit entry for every create and update of the model, and refuses to delete it. This is the
 * audit half of RecordsAudit: a model that is never withdrawn (a log such as owner_changes, a row written
 * once with its parent) uses it alone and needs no withdrawal columns (#194). The architecture tests list
 * those models (NOT_WITHDRAWN_MODELS); every other record uses RecordsAudit.
 *
 * The model declares `protected string $auditModule` and may declare
 * `protected array $auditHidden` with attributes (passwords, tokens) that are
 * never written to the trail, and `protected array $auditMasked` with
 * attributes whose value is never written but whose presence is:
 * the trail records the string `set` when there is a value, `null` when not.
 * `protected array $auditPersonal` lists attributes (names, emails, addresses)
 * whose values are personal text: the entry holds `{before.<field>}` or
 * `{after.<field>}` and the value goes to the audit side table, belonging to
 * auditPersonOwner(), so it can be wiped when that person is removed.
 * `protected array $auditSafe` lists the text columns that may go into the trail
 * as they are (codes, names of things). Every text column must be in one of the
 * four lists, and every safe one in AuditColumnsDeclaredTest's reviewed list:
 * the test fails otherwise (#166). Typed text on a record that belongs to nobody
 * is still personal: auditPersonOwner() returns null and the slots have no owner.
 *
 * Writes that would skip the trail throw: bulk writes on a query and saves with the events switched
 * off (RefusesBulkWrites, #169).
 *
 * @mixin Model
 */
trait AuditsChanges
{
    use RefusesBulkWrites;

    /**
     * Set while NeverDeleted::withdraw() saves, so the update hook does not also write an update
     * entry for the same change. Never set on a log-only model.
     */
    protected bool $withdrawing = false;

    public static function bootAuditsChanges(): void
    {
        static::created(function (self $model) {
            $personal = [];
            $after = $model->auditPersonalSlots($model->auditable($model->getAttributes()), 'after', $personal);
            AuditTrail::record(
                $model->auditModuleName(),
                'create',
                $model->auditSummary('create'),
                $model,
                null,
                $after,
                $personal,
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

            $personal = [];
            $before = $model->auditPersonalSlots($before, 'before', $personal);
            $after = $model->auditPersonalSlots($after, 'after', $personal);

            AuditTrail::record(
                $model->auditModuleName(),
                'update',
                $model->auditSummary('update'),
                $model,
                $before,
                $after,
                $personal,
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

    /** Whose personal text this record holds, for wiping it when they are removed. */
    public function auditPersonOwner(): ?int
    {
        // Read raw: most records have no contact_id column, and a strict model throws on a column it lacks (#151).
        $id = $this->getAttributes()['contact_id'] ?? null;

        return $id === null ? null : (int) $id;
    }

    /**
     * Moves the personal fields among $values into slots ("{$side}.<field>"), leaving the
     * placeholder in their place. An empty value is not personal and stays.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, array{contact: ?int, value: string}>  $personal
     * @return array<string, mixed>
     */
    protected function auditPersonalSlots(array $values, string $side, array &$personal): array
    {
        $fields = property_exists($this, 'auditPersonal') ? $this->auditPersonal : [];
        foreach ($fields as $key) {
            if (! array_key_exists($key, $values) || $values[$key] === null || $values[$key] === '') {
                continue;
            }
            $value = $values[$key];
            $slot = "{$side}.{$key}";
            $personal[$slot] = [
                'contact' => $this->auditPersonOwner(),
                'value' => is_scalar($value) || $value instanceof \Stringable ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ];
            $values[$key] = '{'.$slot.'}';
        }

        return $values;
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

    public function delete(): ?bool
    {
        throw $this->neverDeletedException();
    }

    public function forceDelete(): ?bool
    {
        throw $this->neverDeletedException();
    }

    /**
     * The module named in the trail; a model that does not declare one stops.
     */
    protected function auditModuleName(): string
    {
        // Read from the object's properties: a model may declare none, or leave a typed one unset.
        $module = get_object_vars($this)['auditModule'] ?? '';
        if (! is_string($module) || $module === '') {
            throw new LogicException(static::class.' must declare protected string $auditModule for the audit trail.');
        }

        return $module;
    }

    private function neverDeletedException(): LogicException
    {
        $kept = method_exists($this, 'withdraw') ? 'withdrawn' : 'kept';

        return new LogicException(Str::plural(class_basename($this)).' are '.$kept.', never deleted.');
    }
}
