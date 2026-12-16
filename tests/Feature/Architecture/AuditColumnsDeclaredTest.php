<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Models\Concerns\AuditsChanges;
use Modules\Core\Models\Concerns\NeverDeleted;

/**
 * Every model of every module that writes to the audit trail.
 *
 * @return list<Model>
 */
function auditedModels(): array
{
    $models = [];
    foreach (glob(base_path('modules/*/Models/*.php')) as $file) {
        $class = 'Modules\\'.str_replace(['/', '.php'], ['\\', ''], substr($file, strlen(base_path('modules/'))));
        if (class_exists($class) && in_array(AuditsChanges::class, class_uses_recursive($class), true)) {
            $models[] = new $class;
        }
    }

    return $models;
}

/** @return list<string> */
function auditList(Model $model, string $property): array
{
    return (fn () => property_exists($this, $property) ? $this->{$property} : [])->call($model);
}

it('finds the audited models', function () {
    expect(count(auditedModels()))->toBeGreaterThan(20);
});

// Anything not declared goes into the hashed trail as typed, and can never be wiped (#166). Declare each
// text column personal (a slot of auditPersonOwner(), wiped with them), hidden, masked, or safe (codes,
// names of things, notes about the organisation's own records).
it('declares every text column of every audited model personal, hidden, masked or safe', function () {
    $undeclared = [];
    foreach (auditedModels() as $model) {
        $columns = DB::table('information_schema.columns')
            ->where('table_schema', DB::raw('database()'))->where('table_name', $model->getTable())
            ->whereIn('data_type', ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json'])
            ->pluck('column_name')->all();
        $declared = [...auditList($model, 'auditPersonal'), ...auditList($model, 'auditHidden'), ...auditList($model, 'auditMasked'), ...auditList($model, 'auditSafe')];
        foreach (array_diff($columns, $declared) as $column) {
            $undeclared[] = class_basename($model).'.'.$column;
        }
    }

    expect($undeclared)->toBe([]);
});

it('declares only columns that exist, each in one list', function () {
    foreach (auditedModels() as $model) {
        $lists = [...auditList($model, 'auditPersonal'), ...auditList($model, 'auditHidden'), ...auditList($model, 'auditMasked'), ...auditList($model, 'auditSafe')];
        expect(array_unique($lists))->toHaveCount(count($lists), class_basename($model).' declares a column twice');
        foreach ($lists as $column) {
            expect(Schema::hasColumn($model->getTable(), $column))->toBeTrue(class_basename($model).".{$column} does not exist");
        }
    }
});

it('names whose personal text it is: a contact_id column, or auditPersonOwner() of its own', function () {
    foreach (auditedModels() as $model) {
        if (auditList($model, 'auditPersonal') === [] || Schema::hasColumn($model->getTable(), 'contact_id')) {
            continue;
        }
        $file = (new ReflectionMethod($model, 'auditPersonOwner'))->getFileName();
        expect($file)->not->toEndWith('Concerns/AuditsChanges.php', class_basename($model).' has personal columns but no contact_id: say whose they are in auditPersonOwner()');
    }
});

// withdraw() and current() write and read the withdrawal columns; a model that is never withdrawn opts out of them (#194).
it('gives every withdrawable model the withdrawal columns, and one that is never withdrawn no withdraw()', function () {
    $missing = [];
    foreach (auditedModels() as $model) {
        $withdrawable = in_array(NeverDeleted::class, class_uses_recursive($model), true);
        expect(method_exists($model, 'withdraw'))->toBe($withdrawable, class_basename($model));
        if ($withdrawable && ! Schema::hasColumns($model->getTable(), ['withdrawn_at', 'withdrawn_by', 'withdrawal_reason'])) {
            $missing[] = class_basename($model);
        }
    }
    expect($missing)->toBe([], 'These can be withdrawn but their tables have no withdrawal columns');
});
