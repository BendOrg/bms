<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Modules\Core\Events\ContactWithdrawn;
use Modules\Core\Events\ModuleSwitched;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleDefinition;
use Modules\Core\Modules\ModuleRegistry;

uses(RefreshDatabase::class);

it('announces a withdrawn contact once, with the reason', function () {
    Event::fake([ContactWithdrawn::class]);
    $contact = Contact::factory()->withoutLogin()->create();

    $contact->withdraw('Typed twice');

    Event::assertDispatchedTimes(ContactWithdrawn::class, 1);
    Event::assertDispatched(ContactWithdrawn::class, fn (ContactWithdrawn $e) => $e->contact->is($contact)
        && $e->reason === 'Typed twice' && $e->contact->withdrawn_at !== null);
});

it('undoes the withdrawal when a listener fails, since listeners run inside the transaction', function () {
    $contact = Contact::factory()->withoutLogin()->create();
    Event::listen(ContactWithdrawn::class, fn () => throw new RuntimeException('Listener failed'));

    expect(fn () => $contact->withdraw('Typed twice'))->toThrow(RuntimeException::class, 'Listener failed')
        ->and($contact->fresh()->withdrawn_at)->toBeNull();
});

it('announces a module switch once, after the registry knows the new state', function () {
    $registry = app(ModuleRegistry::class);
    $registry->define(new ModuleDefinition('test', 'Test module', 'For tests.', [], []));
    $seen = [];
    Event::listen(ModuleSwitched::class, function (ModuleSwitched $e) use ($registry, &$seen) {
        $seen[] = [$e->module, $e->on, $registry->isOn($e->module)];
    });

    $registry->switchTo('test', false, 'Not used yet');

    expect($seen)->toBe([['test', false, false]]);
});

it('announces nothing when a switch is refused', function () {
    Event::fake([ModuleSwitched::class]);

    expect(fn () => app(ModuleRegistry::class)->switchTo('no-such-module', false, 'Nope'))->toThrow(InvalidArgumentException::class);
    Event::assertNotDispatched(ModuleSwitched::class);
});
