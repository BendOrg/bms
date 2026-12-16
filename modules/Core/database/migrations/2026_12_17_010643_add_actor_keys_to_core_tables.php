<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One schema convention across Core's tables (#176).
 *
 * Every column naming the contact who did something (created_by, withdrawn_by and the like) gets a
 * foreign key to contacts, as access groups' granted_by and added_by had already, and a removed
 * contact's removal_request_id one to removal_requests. Contacts and requests are never deleted, so the
 * keys never stand in the way of the application; they stop a wrong number being stored.
 *
 * removal_requests' asked_how and status become strings, as every other status is.
 *
 * Before any key is added, every row is checked: a row naming a contact or request that does not exist
 * stops the migration with a list of them, and nothing is changed. Nothing is ever deleted to make a key
 * fit; whoever runs it looks at the rows and decides.
 */
return new class extends Migration
{
    /** [table, column, the table it points at] */
    private const KEYS = [
        ['contacts', 'withdrawn_by', 'contacts'],
        ['contacts', 'removal_request_id', 'removal_requests'],
        ['policy_versions', 'created_by', 'contacts'],
        ['policy_versions', 'reviewed_by', 'contacts'],
        ['access_groups', 'withdrawn_by', 'contacts'],
        ['access_group_abilities', 'withdrawn_by', 'contacts'],
        ['access_group_members', 'withdrawn_by', 'contacts'],
        ['two_step_logins', 'withdrawn_by', 'contacts'],
        ['two_step_recovery_codes', 'withdrawn_by', 'contacts'],
        ['ip_blocks', 'withdrawn_by', 'contacts'],
        ['module_switches', 'created_by', 'contacts'],
        ['removal_requests', 'asked_by', 'contacts'],
        ['removal_requests', 'prepared_by', 'contacts'],
        ['removal_requests', 'confirmed_by', 'contacts'],
        ['removal_requests', 'bills_settled_by', 'contacts'],
        ['removal_requests', 'withdrawn_by', 'contacts'],
    ];

    public function up(): void
    {
        $orphans = $this->orphans();
        if ($orphans !== []) {
            throw new RuntimeException('Some rows name a contact or removal request that does not exist, so their foreign keys (#176) cannot be added. Nothing was changed. Correct these rows by hand (never delete them), then migrate again: '.implode('; ', $orphans).'.');
        }

        foreach (self::KEYS as [$table, $column, $target]) {
            if ($this->hasKey($table, $column)) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($column, $target) {
                $t->foreign($column)->references('id')->on($target);
            });
        }

        Schema::table('removal_requests', function (Blueprint $table) {
            $table->string('asked_how', 20)->change();
            $table->string('status', 20)->default('asked')->change();
        });
    }

    public function down(): void
    {
        Schema::table('removal_requests', function (Blueprint $table) {
            $table->enum('asked_how', ['on_page', 'email', 'paper'])->change();
            $table->enum('status', ['asked', 'prepared', 'waiting', 'done', 'withdrawn'])->default('asked')->change();
        });

        foreach (array_reverse(self::KEYS) as [$table, $column]) {
            if ($this->hasKey($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropForeign([$column]));
            }
        }
    }

    /**
     * The rows that name a contact or request that does not exist, one line per column (at most 20 ids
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
