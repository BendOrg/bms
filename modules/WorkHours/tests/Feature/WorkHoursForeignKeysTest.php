<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\WorkHours\Models\Exemption;

/*
 * Every column of work hours that points at another row has a foreign key (#176). These read the schema
 * without running DDL (CLAUDE.md, rule 13).
 */

it('points every column of work hours that names a contact or row at its table', function () {
    $tables = ['wh_projects', 'wh_tasks', 'wh_paper_sheets', 'wh_entries', 'wh_exemptions', 'wh_board_jobs', 'wh_periods', 'wh_period_bills', 'wh_period_bill_lines', 'wh_org_deals'];
    $missing = [];
    foreach ($tables as $table) {
        $keyed = collect(Schema::getForeignKeys($table))->map(fn (array $key) => $key['columns'])->all();
        foreach (Schema::getColumnListing($table) as $column) {
            // needed_by is the date a board job is needed by, not a person.
            if ((str_ends_with($column, '_by') || str_ends_with($column, '_id')) && $column !== 'needed_by' && ! in_array([$column], $keyed, true)) {
                $missing[] = "{$table}.{$column}";
            }
        }
    }

    expect($missing)->toBe([]);
});

it('lists work-hours rows that would stop a key, and changes nothing', function () {
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_17_075203_add_foreign_keys_to_work_hours_tables.php';
    expect($migration->orphans())->toBe([]);

    $exemption = Exemption::factory()->create();
    DB::statement('SET FOREIGN_KEY_CHECKS=0');
    try {
        DB::table('wh_exemptions')->where('id', $exemption->id)->update(['withdrawn_by' => 987654]);
        $orphans = $migration->orphans();
    } finally {
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    expect($orphans)->toBe(["wh_exemptions.withdrawn_by of wh_exemptions rows {$exemption->id} names no contacts row"])
        ->and(DB::table('wh_exemptions')->where('id', $exemption->id)->exists())->toBeTrue();
});
