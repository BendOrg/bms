<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicySetting;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;

uses(RefreshDatabase::class);

function settingsUser(AccessLevel $level): Contact
{
    $user = Contact::factory()->level($level)->create();
    test()->actingAs($user);

    return $user;
}

function validLine(array $over = []): array
{
    return array_merge(['setting_key' => 'wh.rate_dollars', 'value' => '25', 'effective_from' => '2022-07-01', 'decision_ref' => 'AGM 2022 motion 4'], $over);
}

beforeEach(function () {
    app(SettingRegistry::class)->define(
        new SettingDefinition('wh.rate_dollars', 'wh', 'Rate in dollars', 'money', policy: 'work-contributions'),
        new SettingDefinition('wh.start_months', 'wh', 'Start months', 'months', policy: 'work-contributions'),
        new SettingDefinition('wh.billing', 'wh', 'Who is billed', 'choice', ['owner', 'resident'], policy: 'work-contributions'),
        new SettingDefinition('wh.hours', 'wh', 'Hours per month', 'number', policy: 'work-contributions'),
        new SettingDefinition('wh.sharing', 'wh', 'Share hours', 'yesno', policy: 'work-contributions'),
    );
});

it('lets the treasurer add a line and writes an audit entry', function () {
    $treasurer = settingsUser(AccessLevel::Treasurer);

    $this->post('/settings', validLine())->assertRedirect('/settings#setting-wh.rate_dollars')->assertSessionHasNoErrors();

    $line = PolicySetting::query()->firstOrFail();
    expect($line->value)->toBe('25')->and($line->created_by)->toBe($treasurer->id);
    $entry = AuditEntry::query()->where('action', 'create')->where('subject_type', $line->getMorphClass())->firstOrFail();
    expect($entry->module)->toBe('core')->and($entry->subject_id)->toBe($line->id);
});

it('shows the page with history to the bookkeeper and the auditor, who cannot post', function (AccessLevel $level) {
    $line = new PolicySetting(['setting_key' => 'wh.rate_dollars', 'value' => '20', 'effective_from' => '2016-11-19', 'decision_ref' => 'Policy 2016']);
    $line->save();
    settingsUser($level);

    $this->get('/settings')->assertOk()->assertSee('Rate in dollars')->assertSee('Policy 2016')->assertDontSee('Add a line');
    $this->post('/settings', validLine())->assertForbidden();
    $this->patch("/settings/{$line->id}/withdraw", ['reason' => 'x'])->assertForbidden();
    expect(PolicySetting::query()->count())->toBe(1)->and($line->refresh()->withdrawn_at)->toBeNull();
})->with([AccessLevel::Bookkeeper, AccessLevel::Auditor]);

it('keeps the page from other levels', function () {
    settingsUser(AccessLevel::Neighbour);

    $this->get('/settings')->assertForbidden();
});

it('refuses bad lines', function (array $over, string $field) {
    settingsUser(AccessLevel::Treasurer);

    $this->post('/settings', validLine($over))->assertSessionHasErrors($field);
    expect(PolicySetting::query()->count())->toBe(0);
})->with([
    'month 13' => [['setting_key' => 'wh.start_months', 'value' => '1,13'], 'value'],
    'duplicate month' => [['setting_key' => 'wh.start_months', 'value' => '7,7'], 'value'],
    'month 0' => [['setting_key' => 'wh.start_months', 'value' => '0,7'], 'value'],
    'text for number' => [['setting_key' => 'wh.hours', 'value' => 'four'], 'value'],
    'unknown choice' => [['setting_key' => 'wh.billing', 'value' => 'everyone'], 'value'],
    'empty choice' => [['setting_key' => 'wh.billing', 'value' => ''], 'value'],
    'yesno other' => [['setting_key' => 'wh.sharing', 'value' => 'maybe'], 'value'],
    'money three places' => [['value' => '25.123'], 'value'],
    'money text' => [['value' => '$25'], 'value'],
    'missing decision' => [['decision_ref' => ''], 'decision_ref'],
    'unknown key' => [['setting_key' => 'wh.mystery'], 'setting_key'],
    'bad date' => [['effective_from' => 'soon'], 'effective_from'],
]);

it('accepts good values of every kind, and an empty number', function () {
    settingsUser(AccessLevel::Treasurer);

    foreach ([['wh.start_months', '1,7', '2022-07-01'], ['wh.billing', 'owner', '2022-07-01'], ['wh.hours', '4', '2022-07-01'], ['wh.hours', '', '2023-07-01'], ['wh.sharing', 'no', '2022-07-01'], ['wh.rate_dollars', '25.50', '2022-07-01']] as [$key, $value, $from]) {
        $this->post('/settings', validLine(['setting_key' => $key, 'value' => $value, 'effective_from' => $from]))->assertSessionHasNoErrors();
    }
    expect(PolicySetting::query()->count())->toBe(6)->and(PolicySetting::query()->where('setting_key', 'wh.rate_dollars')->value('value'))->toBe('25.50');
});

it('withdraws a wrong line with a reason and audits it', function () {
    settingsUser(AccessLevel::Treasurer);
    $line = new PolicySetting(['setting_key' => 'wh.rate_dollars', 'value' => '99', 'effective_from' => '2022-07-01', 'decision_ref' => 'Oops']);
    $line->save();

    $this->patch("/settings/{$line->id}/withdraw", ['reason' => ''])->assertSessionHasErrors('reason');
    expect($line->refresh()->withdrawn_at)->toBeNull();

    $this->patch("/settings/{$line->id}/withdraw", ['reason' => 'Typed 99 for 25'])->assertRedirect("/settings#setting-{$line->setting_key}");
    $line->refresh();
    expect($line->withdrawn_at)->not->toBeNull()->and($line->withdrawal_reason)->toBe('Typed 99 for 25');
    expect(AuditEntry::query()->where('action', 'withdraw')->count())->toBe(1);

    $this->patch("/settings/{$line->id}/withdraw", ['reason' => 'again'])->assertStatus(422);
});

it('sends a guest to the log-in page', function () {
    $this->get('/settings')->assertRedirect('/login');
});

it('refuses a second current line with the same key and start date, until the first is withdrawn', function () {
    settingsUser(AccessLevel::Treasurer);
    $this->post('/settings', validLine())->assertSessionHasNoErrors();

    $this->post('/settings', validLine(['value' => '30']))->assertSessionHasErrors('effective_from');
    expect(session('errors')->first('effective_from'))->toBe('A line for wh.rate_dollars starting 2022-07-01 already exists; withdraw it first.');
    expect(PolicySetting::query()->count())->toBe(1);

    PolicySetting::query()->firstOrFail()->withdraw('Wrong');
    $this->post('/settings', validLine(['value' => '30']))->assertSessionHasNoErrors();
    expect(PolicySetting::query()->count())->toBe(2);
});
