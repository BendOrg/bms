<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicySetting;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;

uses(RefreshDatabase::class);

beforeEach(function () {
    app(SettingRegistry::class)->define(
        new SettingDefinition('zz.one', 'zz', 'Made-up one', 'number', policy: 'work-contributions'),
        new SettingDefinition('zz.two', 'zz', 'Made-up two', 'number', policy: 'work-contributions'),
        new SettingDefinition('yy.only', 'yy', 'Made-up only', 'number', policy: 'work-contributions'),
    );
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());
});

it('shows each module as a closed section with its count and how many are not set', function () {
    $line = new PolicySetting(['setting_key' => 'zz.one', 'value' => '5', 'effective_from' => '2020-01-01', 'decision_ref' => 'Made-up decision']);
    $line->save();

    $html = $this->get('/settings')->assertOk()->getContent();

    expect(substr_count($html, '<details data-section'))->toBeGreaterThanOrEqual(2);
    expect($html)->not->toContain('<details data-section open');
    expect($html)->toMatch('/<summary[^>]*>.*zz.*2 settings.*1 not set/si');
    expect($html)->toMatch('/<summary[^>]*>.*yy.*1 setting\b.*1 not set/si');
    expect($html)->toContain('data-sections-toggle');
});

it('opens the section whose form came back with an error', function () {
    $html = $this->followingRedirects()->from('/settings')
        ->post('/settings', ['setting_key' => 'yy.only', 'value' => 'not a number', 'effective_from' => '2020-01-01', 'decision_ref' => 'x'])
        ->getContent();

    expect(substr_count($html, '<details data-section open'))->toBe(1);
    expect($html)->toMatch('/<details data-section open[^>]*>\s*<summary[^>]*>.*yy/si');
});
