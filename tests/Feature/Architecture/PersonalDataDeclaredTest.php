<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Privacy\ContactReference;
use Modules\Core\Privacy\PersonalDataRegistry;

uses(RefreshDatabase::class);

it('declares every column that points at a contact', function () {
    $ignored = ['contacts', 'removal_requests', 'sessions', 'password_reset_tokens', 'jobs', 'job_batches', 'failed_jobs', 'migrations'];

    $columns = DB::select(
        "select table_name as t, column_name as c from information_schema.columns
         where table_schema = database() and data_type like '%int'
           and (column_name like '%contact\\_id' or column_name like '%\\_by'
             or (table_name, column_name) in (select table_name, column_name from information_schema.key_column_usage
                 where table_schema = database() and referenced_table_name = 'contacts' and referenced_column_name = 'id'))"
    );

    $found = collect($columns)
        ->reject(fn ($r) => in_array($r->t, $ignored, true) || str_starts_with($r->t, 'audit_') || str_starts_with($r->t, 'cache'))
        ->map(fn ($r) => "{$r->t}.{$r->c}")
        ->unique()->sort()->values()->all();

    $declared = collect(app(PersonalDataRegistry::class)->references())->map(fn (ContactReference $r) => $r->key())->all();

    expect($found)->not->toBeEmpty()
        ->and(array_values(array_diff($found, $declared)))->toBe([]);
});

it('declares only columns that exist', function () {
    foreach (app(PersonalDataRegistry::class)->references() as $ref) {
        expect(Schema::hasColumn($ref->table, $ref->column))->toBeTrue("{$ref->key()} does not exist");
        expect($ref->kind)->toBe(str_ends_with($ref->column, '_by') ? ContactReference::ACTOR : ContactReference::KEPT);
    }
});
