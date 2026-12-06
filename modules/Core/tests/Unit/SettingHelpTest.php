<?php

use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;
use Tests\TestCase;

uses(TestCase::class);

it('explains every setting the modules define', function () {
    $all = app(SettingRegistry::class)->all();

    expect($all)->not->toBeEmpty();
    expect(collect($all)->filter(fn (SettingDefinition $d) => trim($d->help) === '')->keys()->all())->toBe([]);
});
