<?php

use Illuminate\Database\Console\WipeCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\CoreServiceProvider;

uses(RefreshDatabase::class);

afterEach(function () {
    app()['env'] = 'testing';
    DB::prohibitDestructiveCommands(false);
});

it('refuses the commands that drop tables on production, --force or not', function (string $command) {
    app()['env'] = 'production';
    app()->getProvider(CoreServiceProvider::class)->protectProductionDatabase();

    expect(Artisan::call($command, ['--force' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('prohibited')
        ->and(Schema::hasTable('audit_entries'))->toBeTrue()
        ->and(Schema::hasTable('contacts'))->toBeTrue();
})->with(['db:wipe', 'migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback']);

it('lets them run away from production', function () {
    app()['env'] = 'local';
    app()->getProvider(CoreServiceProvider::class)->protectProductionDatabase();

    $prohibited = (new ReflectionProperty(WipeCommand::class, 'prohibitedFromRunning'))->getValue();

    expect($prohibited)->toBeFalse();
});

it('never rolls back the audit trail tables', function (string $migration) {
    $m = require base_path("modules/Core/database/migrations/{$migration}.php");

    expect(fn () => $m->down())->toThrow(LogicException::class, 'never rolled back');
})->with([
    '2026_12_04_000001_create_audit_entries_table',
    '2026_12_11_000001_add_actor_to_audit_entries',
    '2026_12_28_000001_create_audit_personal_table',
]);
