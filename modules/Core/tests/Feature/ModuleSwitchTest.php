<?php

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ModuleSwitch;
use Modules\Core\Modules\ModuleDefinition;
use Modules\Core\Modules\ModuleRegistry;

function testModule(): ModuleRegistry
{
    $registry = app(ModuleRegistry::class);
    $registry->define(new ModuleDefinition('test', 'Test module', 'For tests.', [], []));
    $abilities = app(AbilityRegistry::class);
    if ($abilities->get('test-ability') === null) {
        $abilities->add(new AbilityDefinition('test-ability', 'test', 'Test ability', 'For tests.', false, objectRule: true));
    }

    return $registry;
}

it('treats a module with no switch as on', function () {
    $registry = testModule();

    expect($registry->isOn('test'))->toBeTrue()
        ->and(fn () => $registry->isOn('no-such-module'))->toThrow(LogicException::class);
});

it('lets the newest switch decide', function () {
    $registry = testModule();

    $registry->switchTo('test', false, 'Not used yet');
    expect($registry->isOn('test'))->toBeFalse();

    $registry->switchTo('test', true, 'Starting to use it');
    expect($registry->isOn('test'))->toBeTrue();

    // Two rows in the same second: the higher id wins.
    $at = now();
    ModuleSwitch::query()->forceCreate(['module' => 'test', 'state' => 'off', 'note' => 'a', 'created_at' => $at, 'updated_at' => $at]);
    ModuleSwitch::query()->forceCreate(['module' => 'test', 'state' => 'on', 'note' => 'b', 'created_at' => $at, 'updated_at' => $at]);
    $registry->forget();

    expect($registry->isOn('test'))->toBeTrue();
});

it('writes an audit entry with the note and the person', function () {
    $registry = testModule();
    $user = Contact::factory()->create();
    $this->actingAs($user);

    $switch = $registry->switchTo('test', false, 'Not used yet');

    $entry = AuditEntry::query()->latest('seq')->first();
    // The note is typed text: a slot with no owner, never hashed in clear (#166).
    expect($entry->getRawOriginal('summary'))->toBe('Test module switched off: {after.note}')
        ->and($entry->text())->toBe('Test module switched off: Not used yet')
        ->and($entry->module)->toBe('core')
        ->and($switch->created_by)->toBe($user->id);
});

it('refuses a blank note and an unknown module', function () {
    $registry = testModule();

    expect(fn () => $registry->switchTo('test', false, '  '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $registry->switchTo('nope', false, 'Why'))->toThrow(InvalidArgumentException::class)
        ->and(ModuleSwitch::query()->count())->toBe(0);
});

it('never edits or deletes a switch', function () {
    $switch = testModule()->switchTo('test', false, 'Why');

    expect(fn () => $switch->delete())->toThrow(LogicException::class)
        ->and(fn () => $switch->forceFill(['state' => 'on'])->save())->toThrow(LogicException::class);
});

it("refuses an off module's abilities and leaves others alone", function () {
    $registry = testModule();
    Gate::define('test-ability', fn () => true);
    $user = Contact::factory()->inGroup('finance-team')->create();
    $this->actingAs($user);

    expect(Gate::allows('test-ability'))->toBeTrue();

    $registry->switchTo('test', false, 'Why');

    expect(Gate::allows('test-ability'))->toBeFalse()
        ->and(Gate::allows('view-modules'))->toBeTrue();

    $registry->switchTo('test', true, 'Back');
    expect(Gate::allows('test-ability'))->toBeTrue();
});

it('answers 404 from the module middleware while off', function () {
    $registry = testModule();
    Route::middleware('web')->get('/_t', fn () => 'ok')->middleware('module:test');

    $this->get('/_t')->assertOk();

    $registry->switchTo('test', false, 'Why');
    $this->get('/_t')->assertNotFound();
});

it('renders the module directive only while on', function () {
    $registry = testModule();
    $template = "@module('test') shown @endmodule";

    expect(trim(Blade::render($template)))->toBe('shown');

    $registry->switchTo('test', false, 'Why');
    expect(trim(Blade::render($template)))->toBe('');
});

it('refuses a note over 200 characters', function () {
    $registry = testModule();

    expect(fn () => $registry->switchTo('test', false, str_repeat('a', 201)))->toThrow(InvalidArgumentException::class)
        ->and(ModuleSwitch::query()->count())->toBe(0);

    $registry->switchTo('test', false, str_repeat('a', 200));
    expect(ModuleSwitch::query()->count())->toBe(1);
});

it('refuses a guest an off module\'s ability', function () {
    $registry = testModule();
    Gate::define('test-ability', fn ($user = null) => true);

    $registry->switchTo('test', false, 'Why');

    expect(Gate::allows('test-ability'))->toBeFalse();
});
