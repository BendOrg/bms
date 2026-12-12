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
        new SettingDefinition('zz.rate', 'zz', 'Made-up rate', 'number', policy: 'work-contributions'),
        new SettingDefinition('zz.empty', 'zz', 'Made-up empty', 'number', policy: 'work-contributions'),
    );
});

function supersedeLine(string $value, string $from, bool $withdrawn = false): PolicySetting
{
    $line = new PolicySetting(['setting_key' => 'zz.rate', 'value' => $value, 'effective_from' => $from, 'decision_ref' => 'Made-up decision']);
    $line->save();
    if ($withdrawn) {
        $line->withdraw('Made-up mistake');
    }

    return $line;
}

it('hides the new-line form until someone asks for it', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());
    supersedeLine('20', '2020-01-01');

    $html = $this->get('/settings')->assertOk()->getContent();

    expect($html)->toMatch('/id="new-line-zz\.rate"\s+hidden\s/');
    expect($html)->toMatch('/id="new-line-zz\.empty"\s+hidden\s/');
});

it('puts a Supersede button behind the newest current line only, carrying its value and date', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());
    supersedeLine('20', '2020-01-01');
    supersedeLine('25', '2022-07-01');
    supersedeLine('99', '2023-01-01', withdrawn: true);

    $html = $this->get('/settings')->getContent();

    expect(substr_count($html, 'data-supersede="new-line-zz.rate"'))->toBe(1);
    expect($html)->not->toContain('data-value="20"');
    expect($html)->toContain('data-value="25"')->toContain('data-from="2022-07-01"');
    expect($html)->not->toContain('data-value="99"');
});

it('offers to add the first line when a setting has none', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());

    $html = $this->get('/settings')->getContent();

    expect($html)->toMatch('/<button[^>]*data-supersede="new-line-zz.empty"[^>]*>\s*Add the first line/');
});

it('shows the form open again when it came back with an error', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());

    $html = $this->followingRedirects()->from('/settings')
        ->post('/settings', ['setting_key' => 'zz.rate', 'value' => 'abc', 'effective_from' => '2020-01-01', 'decision_ref' => 'x'])
        ->getContent();

    expect($html)->not->toMatch('/id="new-line-zz\.rate"\s+hidden\s/');
    expect($html)->toMatch('/id="new-line-zz\.empty"\s+hidden\s/');
});

it('gives the auditor neither the button nor the form', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Auditor)->create());
    supersedeLine('20', '2020-01-01');

    $html = $this->get('/settings')->getContent();

    expect($html)->not->toContain('data-supersede')->not->toContain('new-line-');
});

it('hides the withdraw reason behind a Withdraw button on each current line', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());
    $line = supersedeLine('20', '2020-01-01');

    $html = $this->get('/settings')->getContent();

    expect($html)->toContain('data-withdraw-open="withdraw-'.$line->id.'"');
    expect($html)->toMatch('/id="withdraw-'.$line->id.'"\s+hidden\s/');
});

it('shows the withdraw form open with its message when the reason was missing', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());
    $line = supersedeLine('20', '2020-01-01');

    $html = $this->followingRedirects()->from('/settings')
        ->patch("/settings/{$line->id}/withdraw", ['reason' => '   ', 'withdraw_line' => $line->id])
        ->getContent();

    expect($html)->not->toMatch('/id="withdraw-'.$line->id.'"\s+hidden\s/');
    expect($html)->toContain('Give a reason for withdrawing this line.');
    expect($line->refresh()->withdrawn_at)->toBeNull();
});

it('marks the form that came back with an error so the page can scroll to it', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());

    $html = $this->followingRedirects()->from('/settings')
        ->post('/settings', ['setting_key' => 'zz.rate', 'value' => 'abc', 'effective_from' => '2020-01-01', 'decision_ref' => 'x'])
        ->getContent();

    expect(substr_count($html, 'data-return-here'))->toBe(1);
    expect($html)->toMatch('/id="new-line-zz\.rate"[^>]*data-return-here/');
});

it('shows a superseded line as inactive, with no buttons, while the newest line keeps them', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());
    $old = supersedeLine('6', '2012-01-01');
    $new = supersedeLine('6', '2020-01-01');

    $html = $this->get('/settings')->getContent();

    expect($html)->toContain('Superseded from 2020-01-01');
    expect($html)->not->toContain('data-withdraw-open="withdraw-'.$old->id.'"');
    expect($html)->toContain('data-withdraw-open="withdraw-'.$new->id.'"');
    expect(substr_count($html, 'data-supersede="new-line-zz.rate"'))->toBe(1);
});

it('gives the older line its buttons back when the newer one is withdrawn', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());
    $old = supersedeLine('6', '2012-01-01');
    supersedeLine('7', '2020-01-01', withdrawn: true);

    $html = $this->get('/settings')->getContent();

    expect($html)->not->toContain('Superseded from');
    expect($html)->toContain('data-withdraw-open="withdraw-'.$old->id.'"');
});

it('refuses to withdraw a superseded line', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());
    $old = supersedeLine('6', '2012-01-01');
    supersedeLine('6', '2020-01-01');

    $this->patch("/settings/{$old->id}/withdraw", ['reason' => 'Made-up reason'])->assertStatus(422);
    expect($old->refresh()->withdrawn_at)->toBeNull();
});
