<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Register\Models\Lot;

/*
 * Every column of the register that points at another row has a foreign key (#176). These read the
 * schema without running DDL (CLAUDE.md, rule 13).
 */

it('points every column of the register that names a contact or row at its table', function () {
    $tables = [
        'groups', 'group_memberships', 'lots', 'lot_owners', 'households', 'occupancies', 'final_accounts', 'carer_links',
        'household_agents', 'owner_changes', 'electricity_agreements', 'currency_choices', 'policy_signatures',
    ];
    $missing = [];
    foreach ($tables as $table) {
        $keyed = collect(Schema::getForeignKeys($table))->map(fn (array $key) => $key['columns'])->all();
        foreach (Schema::getColumnListing($table) as $column) {
            if ((str_ends_with($column, '_by') || str_ends_with($column, '_id')) && ! in_array([$column], $keyed, true)) {
                $missing[] = "{$table}.{$column}";
            }
        }
    }

    expect($missing)->toBe([]);
});

it('lists register rows that would stop a key, and changes nothing', function () {
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_17_075202_add_foreign_keys_to_register_tables.php';
    expect($migration->orphans())->toBe([]);

    $lot = Lot::factory()->create();
    DB::statement('SET FOREIGN_KEY_CHECKS=0');
    try {
        DB::table('lots')->where('id', $lot->id)->update(['withdrawn_by' => 987654]);
        $orphans = $migration->orphans();
    } finally {
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    expect($orphans)->toBe(["lots.withdrawn_by of lots rows {$lot->id} names no contacts row"])
        ->and(DB::table('lots')->where('id', $lot->id)->exists())->toBeTrue();
});
