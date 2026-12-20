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
function acdAuditedModels(): array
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
function acdAuditList(Model $model, string $property): array
{
    return (fn () => property_exists($this, $property) ? $this->{$property} : [])->call($model);
}

it('finds the audited models', function () {
    expect(count(acdAuditedModels()))->toBeGreaterThan(20);
});

// Anything not declared goes into the hashed trail as typed, and can never be wiped (#166). Declare each
// text column personal (a slot of auditPersonOwner(), wiped with them), hidden, masked, or safe (codes,
// names of things, notes about the organisation's own records).
it('declares every text column of every audited model personal, hidden, masked or safe', function () {
    $undeclared = [];
    foreach (acdAuditedModels() as $model) {
        $columns = DB::table('information_schema.columns')
            ->where('table_schema', DB::raw('database()'))->where('table_name', $model->getTable())
            ->whereIn('data_type', ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json'])
            ->pluck('column_name')->all();
        $declared = [...acdAuditList($model, 'auditPersonal'), ...acdAuditList($model, 'auditHidden'), ...acdAuditList($model, 'auditMasked'), ...acdAuditList($model, 'auditSafe')];
        foreach (array_diff($columns, $declared) as $column) {
            $undeclared[] = class_basename($model).'.'.$column;
        }
    }

    expect($undeclared)->toBe([]);
});

it('declares only columns that exist, each in one list', function () {
    foreach (acdAuditedModels() as $model) {
        $lists = [...acdAuditList($model, 'auditPersonal'), ...acdAuditList($model, 'auditHidden'), ...acdAuditList($model, 'auditMasked'), ...acdAuditList($model, 'auditSafe')];
        expect(array_unique($lists))->toHaveCount(count($lists), class_basename($model).' declares a column twice');
        foreach ($lists as $column) {
            expect(Schema::hasColumn($model->getTable(), $column))->toBeTrue(class_basename($model).".{$column} does not exist");
        }
    }
});

it('names whose personal text it is: a contact_id column, or auditPersonOwner() of its own', function () {
    foreach (acdAuditedModels() as $model) {
        if (acdAuditList($model, 'auditPersonal') === [] || Schema::hasColumn($model->getTable(), 'contact_id')) {
            continue;
        }
        $file = (new ReflectionMethod($model, 'auditPersonOwner'))->getFileName();
        expect($file)->not->toEndWith('Concerns/AuditsChanges.php', class_basename($model).' has personal columns but no contact_id: say whose they are in auditPersonOwner()');
    }
});

// withdraw() and current() write and read the withdrawal columns; a model that is never withdrawn opts out of them (#194).
it('gives every withdrawable model the withdrawal columns, and one that is never withdrawn no withdraw()', function () {
    $missing = [];
    foreach (acdAuditedModels() as $model) {
        $withdrawable = in_array(NeverDeleted::class, class_uses_recursive($model), true);
        expect(method_exists($model, 'withdraw'))->toBe($withdrawable, class_basename($model));
        if ($withdrawable && ! Schema::hasColumns($model->getTable(), ['withdrawn_at', 'withdrawn_by', 'withdrawal_reason'])) {
            $missing[] = class_basename($model);
        }
    }
    expect($missing)->toBe([], 'These can be withdrawn but their tables have no withdrawal columns');
});

/**
 * Every text column declared $auditSafe, and why it holds no typed text about anybody (#166). A safe column
 * is hashed into the trail as it is and can never be taken out again, so each one is reviewed here: a new
 * safe text column fails until it is added with its reason. Typed text (a reason, a note, a label, details,
 * a name someone typed about a person) is personal instead: a slot of auditPersonOwner(), or a slot with
 * no owner when the record belongs to nobody (docs/decisions.md, 2026-12-17).
 */
const REVIEWED_SAFE_TEXT = [
    'AccessGroup.key' => 'a code',
    'AccessGroup.name' => 'the name of an access group',
    'AccessGroup.description' => 'what an access group is for',
    'AccessGroupAbility.ability' => 'an ability code',
    'Contact.login' => 'the kind of log-in, a code',
    'ElectricityAgreement.version' => 'a version code',
    'Exemption.decision_ref' => 'a reference to a minuted decision',
    'OrgDeal.decision_ref' => 'a reference to a minuted decision',
    'Group.name' => 'the name of a register group',
    'Group.current_name_key' => 'the name of a top-level group, folded for the unique key (#193)',
    'Lot.lot_no' => 'a lot number',
    'ModuleSwitch.module' => 'a module key',
    'ModuleSwitch.state' => 'on or off',
    'OwnerChange.kind' => 'a code',
    'PaperSheet.ref' => 'the reference written on a paper sheet',
    'PeriodBillLine.currency' => 'a code',
    'PeriodBillLine.lot_no' => 'a lot number',
    'Policy.description' => 'what a policy is about',
    'Policy.key' => 'a code',
    'Policy.kind' => 'a code',
    'Policy.module' => 'a module key',
    'Policy.signed_by' => 'a code for who signs',
    'Policy.title' => 'the title of a policy',
    'PolicyVersion.file_path' => 'a stored file name BMS made',
    'PolicyVersion.status' => 'a code',
    'PolicyVersionSetting.setting_key' => 'a setting key',
    'PolicyVersionSetting.value' => 'a rule value of the organisation',
    'Project.budget_line_ref' => 'a budget line code',
    'Project.name' => 'the name of a project',
    'RemovalRequest.asked_how' => 'a code',
    'RemovalRequest.status' => 'a code',
    'Task.scope' => 'a code',
    'CurrencyChoice.currency' => 'a code',
];

/** Columns that hold typed text by their name, and are never safe. */
const NEVER_SAFE_TEXT = '/(^|_)(reason|reasons|note|notes|details|label|comment|comments)$/';

it('declares a text column safe only when it is a reviewed exception, and typed text never', function () {
    $unreviewed = [];
    $typed = [];
    $stale = REVIEWED_SAFE_TEXT;
    foreach (acdAuditedModels() as $model) {
        $text = DB::table('information_schema.columns')
            ->where('table_schema', DB::raw('database()'))->where('table_name', $model->getTable())
            ->whereIn('data_type', ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json'])
            ->pluck('column_name')->all();
        foreach (array_intersect(acdAuditList($model, 'auditSafe'), $text) as $column) {
            $name = class_basename($model).'.'.$column;
            unset($stale[$name]);
            if (preg_match(NEVER_SAFE_TEXT, $column) === 1) {
                $typed[] = $name;
            } elseif (! array_key_exists($name, REVIEWED_SAFE_TEXT)) {
                $unreviewed[] = $name;
            }
        }
    }

    expect($typed)->toBe([], 'Typed text is personal: a slot of auditPersonOwner(), or of nobody')
        ->and($unreviewed)->toBe([], 'A safe text column is hashed in clear for ever: review it and add it to REVIEWED_SAFE_TEXT, or declare it personal')
        ->and(array_keys($stale))->toBe([], 'These are no longer safe text columns: take them off REVIEWED_SAFE_TEXT');
});

it('keeps every withdrawal reason out of the trail in clear', function () {
    $clear = [];
    foreach (acdAuditedModels() as $model) {
        if (Schema::hasColumn($model->getTable(), 'withdrawal_reason') && ! in_array('withdrawal_reason', acdAuditList($model, 'auditPersonal'), true)) {
            $clear[] = class_basename($model);
        }
    }

    expect($clear)->toBe([], 'withdraw() keeps the reason in a slot; declare withdrawal_reason personal so updates agree (#165)');
});
