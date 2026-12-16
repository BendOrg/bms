<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The register's actor columns get their foreign keys, as Core's did (#176).
 *
 * Every column naming the contact who did something (withdrawn_by, final_accounts.done_by,
 * policy_signatures.recorded_by) gets a key to contacts. Every other column of the register that points
 * at a row (lot_id, household_id, contact_id and the like) had its key from the start. Contacts are never
 * deleted, so the keys never stand in the way of the application; they stop a wrong number being stored.
 *
 * Before any key is added, every row is checked: a row naming a contact that does not exist stops the
 * migration with a list of them, and nothing is changed. Nothing is ever deleted to make a key fit;
 * whoever runs it looks at the rows and decides.
 */
return new class extends Migration
{
    /** [table, column, the table it points at] */
    private const KEYS = [
        ['groups', 'withdrawn_by', 'contacts'],
        ['group_memberships', 'withdrawn_by', 'contacts'],
        ['lots', 'withdrawn_by', 'contacts'],
        ['lot_owners', 'withdrawn_by', 'contacts'],
        ['households', 'withdrawn_by', 'contacts'],
        ['occupancies', 'withdrawn_by', 'contacts'],
        ['final_accounts', 'withdrawn_by', 'contacts'],
        ['final_accounts', 'done_by', 'contacts'],
        ['carer_links', 'withdrawn_by', 'contacts'],
        ['household_agents', 'withdrawn_by', 'contacts'],
        ['electricity_agreements', 'withdrawn_by', 'contacts'],
        ['currency_choices', 'withdrawn_by', 'contacts'],
        ['policy_signatures', 'withdrawn_by', 'contacts'],
        ['policy_signatures', 'recorded_by', 'contacts'],
    ];

    public function up(): void
    {
        $orphans = $this->orphans();
        if ($orphans !== []) {
            throw new RuntimeException('Some register rows name a contact that does not exist, so their foreign keys (#176) cannot be added. Nothing was changed. Correct these rows by hand (never delete them), then migrate again: '.implode('; ', $orphans).'.');
        }

        foreach (self::KEYS as [$table, $column, $target]) {
            if ($this->hasKey($table, $column)) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($column, $target) {
                $t->foreign($column)->references('id')->on($target);
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::KEYS) as [$table, $column]) {
            if ($this->hasKey($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropForeign([$column]));
            }
        }
    }

    /**
     * The rows that name a contact that does not exist, one line per column (at most 20 ids
     * each). Public so a test can check it without running the migration's DDL.
     *
     * @return list<string>
     */
    public function orphans(): array
    {
        $orphans = [];
        foreach (self::KEYS as [$table, $column, $target]) {
            $ids = DB::table($table)
                ->whereNotNull("{$table}.{$column}")
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from("{$target} as t")->whereColumn('t.id', "{$table}.{$column}"))
                ->orderBy("{$table}.id")
                ->limit(20)
                ->pluck("{$table}.id")
                ->all();
            if ($ids !== []) {
                $orphans[] = "{$table}.{$column} of {$table} rows ".implode(', ', $ids)." names no {$target} row";
            }
        }

        return $orphans;
    }

    private function hasKey(string $table, string $column): bool
    {
        foreach (Schema::getForeignKeys($table) as $key) {
            if ($key['columns'] === [$column]) {
                return true;
            }
        }

        return false;
    }
};
