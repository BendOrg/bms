<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Concerns\RecordsAudit;

uses(RefreshDatabase::class);

class AuditedWidget extends Model
{
    use RecordsAudit;

    protected $table = 'audited_widgets';

    protected $guarded = [];

    protected string $auditModule = 'testing';

    protected array $auditHidden = ['secret'];
}

class MaskedWidget extends Model
{
    use RecordsAudit;

    protected $table = 'audited_widgets';

    protected $guarded = [];

    protected string $auditModule = 'testing';

    protected array $auditMasked = ['colour'];
}

class UnlabelledWidget extends Model
{
    use RecordsAudit;

    protected $table = 'audited_widgets';

    protected $guarded = [];
}

beforeEach(function () {
    // A temporary table: plain CREATE TABLE commits the test's transaction.
    Schema::create('audited_widgets', function ($table) {
        $table->temporary();
        $table->id();
        $table->string('name');
        $table->string('colour')->nullable();
        $table->string('secret')->nullable();
        $table->timestamp('withdrawn_at')->nullable();
        $table->unsignedBigInteger('withdrawn_by')->nullable();
        $table->string('withdrawal_reason')->nullable();
        $table->timestamps();
    });

    expect(DB::selectOne('select @@in_transaction as t')->t)->toBe(1);
});

it('writes one create entry when a model is created', function () {
    $widget = AuditedWidget::create(['name' => 'Gate', 'colour' => 'green']);

    $entries = AuditEntry::all();
    expect($entries)->toHaveCount(1);

    $entry = $entries->first();
    expect($entry->module)->toBe('testing')
        ->and($entry->action)->toBe('create')
        ->and($entry->subject_type)->toBe($widget->getMorphClass())
        ->and($entry->subject_id)->toBe($widget->id)
        ->and($entry->before_values)->toBeNull()
        ->and($entry->after_values)->toMatchArray(['name' => 'Gate', 'colour' => 'green']);
});

it('records only the changed field on update', function () {
    $widget = AuditedWidget::create(['name' => 'Gate', 'colour' => 'green']);
    $this->travel(5)->minutes();

    $widget->update(['colour' => 'blue']);

    $entry = AuditEntry::where('action', 'update')->sole();
    expect($entry->before_values)->toBe(['colour' => 'green'])
        ->and($entry->after_values)->toBe(['colour' => 'blue']);
});

it('never writes an audit-hidden field to the trail', function () {
    $widget = AuditedWidget::create(['name' => 'Gate', 'secret' => 'hunter2-create']);
    $widget->update(['secret' => 'hunter2-update']);
    $widget->update(['name' => 'Gate 2', 'secret' => 'hunter2-again']);

    $raw = DB::table('audit_entries')->get()->map(fn ($r) => json_encode($r))->implode("\n");

    expect(AuditEntry::count())->toBe(2)
        ->and($raw)->not->toContain('hunter2')
        ->and($raw)->not->toContain('secret');
});

it('writes no update entry when only a hidden field changes', function () {
    $widget = AuditedWidget::create(['name' => 'Gate', 'secret' => 'one']);
    $widget->update(['secret' => 'two']);

    expect(AuditEntry::where('action', 'update')->count())->toBe(0);
});

it('names the model that forgot its audit module', function () {
    UnlabelledWidget::create(['name' => 'Gate']);
})->throws(LogicException::class, 'UnlabelledWidget');

it('refuses to withdraw a record with unsaved changes', function () {
    $widget = AuditedWidget::create(['name' => 'Gate']);
    $widget->name = 'Changed';

    $widget->withdraw('typo');
})->throws(LogicException::class, 'unsaved');

it('refuses to delete an audited model', function () {
    AuditedWidget::create(['name' => 'Gate'])->delete();
})->throws(LogicException::class, 'are withdrawn, never deleted');

it('refuses to force delete an audited model', function () {
    AuditedWidget::create(['name' => 'Gate'])->forceDelete();
})->throws(LogicException::class, 'are withdrawn, never deleted');

it('withdraws a record with a reason', function () {
    $kept = AuditedWidget::create(['name' => 'Keep']);
    $widget = AuditedWidget::create(['name' => 'Gate']);

    $widget->withdraw('typo');

    $entry = AuditEntry::where('action', 'withdraw')->sole();
    expect($entry->subject_id)->toBe($widget->id)
        ->and($entry->after_values)->toMatchArray(['withdrawal_reason' => 'typo'])
        ->and(AuditEntry::where('action', 'update')->count())->toBe(0)
        ->and($widget->fresh()->withdrawal_reason)->toBe('typo')
        ->and($widget->fresh()->withdrawn_at)->not->toBeNull()
        ->and(AuditedWidget::current()->pluck('id')->all())->toBe([$kept->id])
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('gives consecutive seq numbers inside nested transactions', function () {
    DB::transaction(function () {
        AuditTrail::record('testing', 'outer', 'Outer');
        DB::transaction(function () {
            AuditTrail::record('testing', 'inner', 'Inner');
        });
        AuditTrail::record('testing', 'outer', 'Outer again');
    });

    expect(AuditEntry::orderBy('seq')->pluck('seq')->all())->toBe([1, 2, 3])
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('records a masked field as set or null, never its value', function () {
    $widget = MaskedWidget::create(['name' => 'Gate', 'colour' => 'secret-green']);
    $widget->update(['colour' => 'secret-blue']);
    $widget->update(['colour' => null]);

    $create = AuditEntry::where('action', 'create')->sole();
    $updates = AuditEntry::where('action', 'update')->orderBy('seq')->get();
    $raw = DB::table('audit_entries')->get()->map(fn ($r) => json_encode($r))->implode("\n");

    expect($create->after_values)->toMatchArray(['name' => 'Gate', 'colour' => 'set'])
        ->and($updates[0]->before_values)->toBe(['colour' => 'set'])
        ->and($updates[0]->after_values)->toBe(['colour' => 'set'])
        ->and($updates[1]->before_values)->toBe(['colour' => 'set'])
        ->and($updates[1]->after_values)->toBe(['colour' => null])
        ->and($raw)->not->toContain('secret-');
});
