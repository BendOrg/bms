<?php

namespace Modules\Core\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\NullDispatcher;
use Modules\Core\Audit\BulkWriteRefused;

/**
 * An audited table is written one model at a time, with its events on, so every change reaches the
 * audit trail (#169, CLAUDE.md rule 9). The model's queries use AuditedBuilder, which refuses bulk
 * writes; a save with the events switched off (saveQuietly, updateQuietly, withoutEvents) throws.
 *
 * RecordsAudit uses this trait, and so do the trail's own models.
 *
 * @mixin Model
 */
trait RefusesBulkWrites
{
    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return AuditedBuilder<$this>
     */
    public function newEloquentBuilder($query): AuditedBuilder
    {
        return (new AuditedBuilder($query))->setModel($this);
    }

    /** @param  Builder<static>  $query */
    protected function performInsert(Builder $query)
    {
        return parent::performInsert($this->forModelSave($query));
    }

    /** @param  Builder<static>  $query */
    protected function performUpdate(Builder $query)
    {
        return parent::performUpdate($this->forModelSave($query));
    }

    /** @param  Builder<static>  $query */
    protected function performInsertOrIgnore(Builder $query, array|string|null $uniqueBy)
    {
        return parent::performInsertOrIgnore($this->forModelSave($query), $uniqueBy);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    private function forModelSave(Builder $query): Builder
    {
        $dispatcher = static::getEventDispatcher();
        if ($dispatcher === null || $dispatcher instanceof NullDispatcher) {
            throw BulkWriteRefused::eventsOff(static::class);
        }

        return $query instanceof AuditedBuilder ? $query->forModelSave() : $query;
    }
}
