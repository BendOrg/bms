<?php

namespace Modules\Core\Import;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

/** One write of the old BMS import: who it is made by, the group everyone goes in, and which new record came from which old one. */
class ImportRun
{
    private const BATCH = 200;

    /** @var array<string, Model> */
    private array $made = [];

    public function __construct(public readonly Contact $by, public readonly AccessGroup $accessGroup) {}

    public function remember(string $oldTable, int $oldId, Model $new): void
    {
        $this->made["{$oldTable}:{$oldId}"] = $new;
    }

    public function find(string $oldTable, int $oldId): ?Model
    {
        return $this->made["{$oldTable}:{$oldId}"] ?? null;
    }

    /**
     * Saves each item through $save, in transactions of at most 200 (rule 14).
     *
     * @param  iterable<mixed>  $items
     * @param  callable(mixed): mixed  $save
     */
    public function inBatches(iterable $items, callable $save): void
    {
        $batch = [];
        foreach ($items as $item) {
            $batch[] = $item;
            if (count($batch) === self::BATCH) {
                $this->commit($batch, $save);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $this->commit($batch, $save);
        }
    }

    /**
     * One attempt only, unlike rule 14's usual three. A batch also changes contacts saved before it and adds to
     * the report's counts; a deadlock retry would run it again on models the rollback left looking saved, so
     * their changes would be lost without a word, and count its rows twice in the append-only finished entry.
     * A deadlock stops the import instead, loudly, and the runbook says to rebuild the database and run it again.
     *
     * @param  list<mixed>  $batch
     */
    private function commit(array $batch, callable $save): void
    {
        DB::transaction(function () use ($batch, $save) {
            foreach ($batch as $item) {
                $save($item);
            }
        }, 1);
    }
}
