<?php

namespace Modules\Core\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Audit\BulkWriteRefused;

/**
 * The query builder of an audited model (#169). It reads as any builder does, but refuses every write
 * that would skip the model's events and so the audit trail: update(), delete(), insert(), upsert(),
 * increment() and the like on a query. The model's own save() still writes through it: RefusesBulkWrites
 * marks the builder of that one save.
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends Builder<TModel>
 */
class AuditedBuilder extends Builder
{
    /** Writes the query builder would pass straight to the database (names in lower case). */
    private const PASSED_WRITES = [
        'insert', 'insertgetid', 'insertorignore', 'insertorignorereturning', 'insertusing', 'insertorignoreusing',
        'updateorinsert', 'updatefrom', 'truncate',
    ];

    private bool $modelWrite = false;

    /** Lets the one write of a model's own save() through. Only RefusesBulkWrites calls it. */
    public function forModelSave(): static
    {
        $this->modelWrite = true;

        return $this;
    }

    public function update(array $values)
    {
        $this->refuseUnlessModelSave('update');

        return parent::update($values);
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        $this->refuseUnlessModelSave('upsert');

        return parent::upsert($values, $uniqueBy, $update);
    }

    public function touch($column = null)
    {
        $this->refuseUnlessModelSave('touch');

        return parent::touch($column);
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        $this->refuseUnlessModelSave('increment');

        return parent::increment($column, $amount, $extra);
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        $this->refuseUnlessModelSave('decrement');

        return parent::decrement($column, $amount, $extra);
    }

    public function incrementEach(array $columns, array $extra = [])
    {
        $this->refuseUnlessModelSave('incrementEach');

        return parent::incrementEach($columns, $extra);
    }

    public function decrementEach(array $columns, array $extra = [])
    {
        $this->refuseUnlessModelSave('decrementEach');

        return parent::decrementEach($columns, $extra);
    }

    /** Never allowed, not even for a model: audited records are withdrawn, never deleted. */
    public function delete()
    {
        throw BulkWriteRefused::onQuery($this->model::class, 'delete');
    }

    public function forceDelete()
    {
        throw BulkWriteRefused::onQuery($this->model::class, 'forceDelete');
    }

    public function __call($method, $parameters)
    {
        if (in_array(strtolower($method), self::PASSED_WRITES, true)) {
            $this->refuseUnlessModelSave($method);
        }

        return parent::__call($method, $parameters);
    }

    private function refuseUnlessModelSave(string $method): void
    {
        if (! $this->modelWrite) {
            throw BulkWriteRefused::onQuery($this->model::class, $method);
        }
    }
}
