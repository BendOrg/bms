<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;

/*
 * One schema convention across Core's tables (#176). These read the schema and build blueprints without
 * running them: a test never runs DDL (CLAUDE.md, rule 13).
 */

const CORE_TABLES = [
    'contacts', 'policies', 'policy_versions', 'policy_version_settings', 'access_groups', 'access_group_abilities',
    'access_group_members', 'two_step_logins', 'two_step_recovery_codes', 'ip_blocks', 'module_switches', 'removal_requests',
];

function foreignKeyTarget(string $table, string $column): ?string
{
    foreach (Schema::getForeignKeys($table) as $key) {
        if ($key['columns'] === [$column]) {
            return $key['foreign_table'];
        }
    }

    return null;
}

it('points every actor column of Core\'s tables at contacts', function () {
    $missing = [];
    foreach (CORE_TABLES as $table) {
        foreach (Schema::getColumnListing($table) as $column) {
            if (str_ends_with($column, '_by') && $column !== 'adopted_by' && $column !== 'signed_by' && foreignKeyTarget($table, $column) !== 'contacts') {
                $missing[] = "{$table}.{$column}";
            }
        }
    }

    expect($missing)->toBe([]);
});

it('points a removed contact at its removal request', function () {
    expect(foreignKeyTarget('contacts', 'removal_request_id'))->toBe('removal_requests');
});

it('keeps removal requests\' status and asked_how as strings, as every other status is', function () {
    $types = collect(Schema::getColumns('removal_requests'))->pluck('type_name', 'name');

    expect($types['status'])->toBe('varchar')->and($types['asked_how'])->toBe('varchar');
});

it('refuses a removal request status or way of asking the enum used to refuse', function () {
    $person = Contact::factory()->create();
    $request = fn (array $values) => (new RemovalRequest)->forceFill([
        'contact_id' => $person->id, 'asked_at' => now(), 'asked_how' => 'on_page', 'asked_by' => $person->id, ...$values,
    ]);

    expect(fn () => $request(['status' => 'lost'])->save())->toThrow(LogicException::class, 'cannot be lost')
        ->and(fn () => $request(['asked_how' => 'phone'])->save())->toThrow(LogicException::class, 'asked on')
        ->and(RemovalRequest::query()->count())->toBe(0);

    $made = $request([]);
    $made->save();
    expect($made->fresh()->status)->toBe(RemovalRequest::ASKED);
});

it('lists rows that would stop a key, and changes nothing', function () {
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_17_010643_add_actor_keys_to_core_tables.php';
    expect($migration->orphans())->toBe([]);

    $contact = Contact::factory()->create();
    DB::statement('SET FOREIGN_KEY_CHECKS=0');
    try {
        DB::table('contacts')->where('id', $contact->id)->update(['withdrawn_by' => 987654]);
        $orphans = $migration->orphans();
    } finally {
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    expect($orphans)->toBe(["contacts.withdrawn_by of contacts rows {$contact->id} names no contacts row"])
        ->and(DB::table('contacts')->where('id', $contact->id)->exists())->toBeTrue();
});

it('builds actor and withdrawal columns with the Blueprint macros', function () {
    $blueprint = new Blueprint(Schema::getConnection(), 'xx_things', function (Blueprint $table) {
        $table->actor('created_by');
        $table->actor('asked_by', nullable: false);
        $table->withdrawable();
    });

    $columns = collect($blueprint->getColumns())->keyBy('name');
    $keys = collect($blueprint->getCommands())->where('name', 'foreign')->map(fn ($c) => [$c->columns, $c->on])->values()->all();

    expect($columns->keys()->all())->toBe(['created_by', 'asked_by', 'withdrawn_at', 'withdrawn_by', 'withdrawal_reason'])
        ->and($columns['created_by']->nullable)->toBeTrue()
        ->and($columns['asked_by']->nullable ?? false)->toBeFalse()
        ->and($columns['withdrawn_by']->nullable)->toBeTrue()
        ->and($columns['withdrawal_reason']->length)->toBe(255)
        ->and($keys)->toBe([[['created_by'], 'contacts'], [['asked_by'], 'contacts'], [['withdrawn_by'], 'contacts']]);
});
