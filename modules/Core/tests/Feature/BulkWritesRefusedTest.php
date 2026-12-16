<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\BulkWriteRefused;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\AuditPersonal;
use Modules\Core\Models\Concerns\RecordsAudit;

uses(RefreshDatabase::class);

class BulkWidget extends Model
{
    use RecordsAudit;

    protected $table = 'bulk_widgets';

    protected $guarded = [];

    protected string $auditModule = 'core';

    protected array $auditSafe = ['name'];
}

beforeEach(function () {
    // A temporary table: plain CREATE TABLE commits the test's transaction.
    Schema::create('bulk_widgets', function ($table) {
        $table->temporary();
        $table->id();
        $table->string('name');
        $table->unsignedInteger('count')->default(0);
        $table->timestamp('withdrawn_at')->nullable();
        $table->unsignedBigInteger('withdrawn_by')->nullable();
        $table->string('withdrawal_reason')->nullable();
        $table->timestamps();
    });
    $this->widget = BulkWidget::create(['name' => 'Gate']);
});

it('still creates, changes and withdraws one model at a time, each with its entry', function () {
    $this->widget->update(['name' => 'Gate 2']);
    $this->widget->count = 3;
    $this->widget->save();
    $this->widget->withdraw('Made by mistake');
    BulkWidget::query()->firstOrCreate(['name' => 'Shed']);

    expect(AuditEntry::query()->pluck('action')->all())->toBe(['create', 'update', 'update', 'withdraw', 'create'])
        ->and(BulkWidget::query()->where('name', 'Gate 2')->value('count'))->toBe(3)
        ->and(BulkWidget::query()->count())->toBe(2);
});

it('refuses bulk writes on a query', function (Closure $write) {
    expect(fn () => $write())->toThrow(BulkWriteRefused::class);
    expect(BulkWidget::query()->sole()->only(['name', 'count']))->toBe(['name' => 'Gate', 'count' => 0])
        ->and(AuditEntry::query()->count())->toBe(1);
})->with([
    'update' => fn () => BulkWidget::query()->where('name', 'Gate')->update(['name' => 'Other']),
    'delete' => fn () => BulkWidget::query()->delete(),
    'forceDelete' => fn () => BulkWidget::query()->forceDelete(),
    'insert' => fn () => BulkWidget::insert(['name' => 'Other']),
    'insertGetId' => fn () => BulkWidget::query()->insertGetId(['name' => 'Other']),
    'insertOrIgnore' => fn () => BulkWidget::query()->insertOrIgnore(['name' => 'Other']),
    'upsert' => fn () => BulkWidget::query()->upsert([['id' => 1, 'name' => 'Other']], ['id']),
    'updateOrInsert' => fn () => BulkWidget::query()->updateOrInsert(['name' => 'Gate'], ['name' => 'Other']),
    'increment on a query' => fn () => BulkWidget::query()->increment('count'),
    'decrementEach on a query' => fn () => BulkWidget::query()->decrementEach(['count' => 1]),
    'touch on a query' => fn () => BulkWidget::query()->touch(),
    'truncate' => fn () => BulkWidget::query()->truncate(),
    'increment on a model' => fn () => BulkWidget::query()->sole()->increment('count'),
]);

it('refuses saves with the model events switched off', function (Closure $write) {
    expect(fn () => $write())->toThrow(BulkWriteRefused::class);
    expect(BulkWidget::query()->count())->toBe(1)
        ->and(BulkWidget::query()->sole()->name)->toBe('Gate');
})->with([
    'saveQuietly' => function () {
        $w = BulkWidget::query()->sole();
        $w->name = 'Other';
        $w->saveQuietly();
    },
    'updateQuietly' => fn () => BulkWidget::query()->sole()->updateQuietly(['name' => 'Other']),
    'createQuietly' => fn () => BulkWidget::createQuietly(['name' => 'Other']),
    'withoutEvents' => fn () => Model::withoutEvents(fn () => BulkWidget::query()->sole()->update(['name' => 'Other'])),
]);

it('refuses bulk writes on the trail\'s own models too', function () {
    AuditTrail::record('core', 'test', 'One', null, null, null, ['who' => ['contact' => null, 'value' => 'Somebody']]);

    expect(fn () => AuditEntry::query()->update(['summary' => 'Changed']))->toThrow(BulkWriteRefused::class)
        ->and(fn () => AuditEntry::query()->delete())->toThrow(BulkWriteRefused::class)
        ->and(fn () => AuditPersonal::query()->update(['value' => null]))->toThrow(BulkWriteRefused::class)
        ->and(AuditEntry::query()->where('summary', 'One')->exists())->toBeTrue();
});

it('leaves raw table access to the few places that need it', function () {
    // PersonalText wipes audit_personal on a removal through DB::table, which is not a model's builder.
    AuditTrail::record('core', 'test', 'One', null, null, null, ['who' => ['contact' => null, 'value' => 'Somebody']]);

    expect(DB::table('audit_personal')->where('slot', 'who')->update(['value' => null, 'salt' => null]))->toBe(1);
});
