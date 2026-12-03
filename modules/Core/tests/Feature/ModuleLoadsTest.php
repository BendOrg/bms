<?php

it('registers the core view namespace', function () {
    $hints = app('view')->getFinder()->getHints();

    expect($hints)->toHaveKey('core')
        ->and($hints['core'])->toContain(base_path('modules/Core/resources/views'));
});

it('registers the Core migrations path', function () {
    expect(app('migrator')->paths())->toContain(base_path('modules/Core/database/migrations'));
});
