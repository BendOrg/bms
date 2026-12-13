<?php

use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;

it('finds a declared ability by key', function () {
    $r = new AbilityRegistry;
    $r->add(new AbilityDefinition('view-audit', 'core', 'See the audit trail', 'Read the audit trail.', false));
    expect($r->get('view-audit')->module)->toBe('core')
        ->and($r->get('nope'))->toBeNull()
        ->and($r->forModule('core'))->toHaveCount(1)
        ->and($r->forModule('register'))->toBe([]);
});

it('refuses the same key twice', function () {
    $r = new AbilityRegistry;
    $r->add(new AbilityDefinition('view-audit', 'core', 'A', 'a', false));
    $r->add(new AbilityDefinition('view-audit', 'core', 'A', 'a', false));
})->throws(LogicException::class, 'already declared');

it('leaves object rules out of the tickable list', function () {
    $r = new AbilityRegistry;
    $r->add(
        new AbilityDefinition('view-audit', 'core', 'A', 'a', false),
        new AbilityDefinition('see-person', 'register', 'B', 'b', false, objectRule: true),
    );
    expect(collect($r->tickable())->pluck('key')->all())->toBe(['view-audit'])
        ->and($r->all())->toHaveCount(2);
});
