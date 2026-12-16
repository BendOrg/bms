<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Pages\PageSlots;

uses(RefreshDatabase::class);

/* Host pages show other modules' facts through slots (#130). Any small view does; this one prints "(i) $text". */
const SLOT_VIEW = 'workhours::register.role-help';

it('renders what modules add to a slot, with the context and their data, in the order added', function () {
    $slots = new PageSlots;
    $slots->add('host.place', 'workhours', SLOT_VIEW, fn (array $c) => ['text' => "first for {$c['who']}"]);
    $slots->add('host.place', 'workhours', SLOT_VIEW, fn (array $c) => ['text' => 'second']);
    $slots->add('host.elsewhere', 'workhours', SLOT_VIEW, fn (array $c) => ['text' => 'not here']);

    $html = (string) $slots->render('host.place', ['who' => 'Ann', 'missing' => false]);

    expect($html)->toContain('(i) first for Ann')->toContain('(i) second')->not->toContain('not here')
        ->and(strpos($html, 'first'))->toBeLessThan(strpos($html, 'second'))
        ->and((string) $slots->render('host.nobody'))->toBe('');
});

it('leaves out a contribution whose data is null, and every one of a module that is switched off', function () {
    $slots = new PageSlots;
    $slots->add('host.place', 'workhours', SLOT_VIEW, fn (array $c) => null);
    expect((string) $slots->render('host.place', ['missing' => false]))->toBe('')
        ->and($slots->has('host.place'))->toBeTrue();

    $slots->add('host.place', 'workhours', SLOT_VIEW, fn (array $c) => ['text' => 'shown']);
    app(ModuleRegistry::class)->switchTo('workhours', false, 'Test');

    expect((string) $slots->render('host.place', ['missing' => false]))->toBe('')
        ->and($slots->has('host.place'))->toBeFalse();
});

it('gives Blade the @pageSlot directive', function () {
    app(PageSlots::class)->add('host.blade', 'workhours', SLOT_VIEW, fn (array $c) => ['text' => $c['text'].'!']);

    expect(Blade::render("@pageSlot('host.blade', ['text' => 'hello', 'missing' => false])"))->toContain('(i) hello!');
});
