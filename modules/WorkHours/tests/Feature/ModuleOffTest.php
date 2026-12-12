<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicySetting;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Settings\SettingRegistry;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\tests\Feature\RulesFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    RulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

function switchWorkHours(bool $on): void
{
    app(ModuleRegistry::class)->switchTo('workhours', $on, 'Test');
}

it('answers 404 on every work-hours route while the module is off', function () {
    $treasurer = Contact::factory()->level(AccessLevel::Treasurer)->create();
    $this->actingAs($treasurer);
    switchWorkHours(false);

    $checked = 0;
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'work-hours')) {
            continue;
        }
        expect($route->gatherMiddleware())->toContain('module:workhours');
        $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
        $method = in_array('GET', $route->methods(), true) ? 'get' : 'post';
        $this->$method($uri)->assertNotFound();
        $checked++;
    }

    expect($checked)->toBeGreaterThan(30);
});

it('still serves work-hours routes while the module is on', function () {
    $treasurer = Contact::factory()->level(AccessLevel::Treasurer)->create();

    $this->actingAs($treasurer);
    $this->get('/work-hours/periods')->assertRedirect();
    $this->get('/work-hours/reports')->assertStatus(302);
    $this->get('/work-hours/exemptions')->assertOk();
});

it('shows no wh. setting on the settings page while off and shows them again when on', function () {
    $treasurer = Contact::factory()->level(AccessLevel::Treasurer)->create();
    $this->actingAs($treasurer);

    $this->get('/settings')->assertSee('wh.hours_per_period')->assertSee('wh.roles_owing');

    switchWorkHours(false);
    $this->get('/settings')->assertDontSee('wh.hours_per_period')->assertDontSee('wh.roles_owing');

    switchWorkHours(true);
    $this->get('/settings')->assertSee('wh.hours_per_period');
});

it('refuses adding or withdrawing a wh. setting line while off', function () {
    $treasurer = Contact::factory()->level(AccessLevel::Treasurer)->create();
    $this->actingAs($treasurer);
    // The old page still writes dated lines until it goes (Task 4, #86), so this test makes its own.
    $line = new PolicySetting(['setting_key' => 'wh.rate_per_hour', 'value' => '25', 'effective_from' => '2016-07-01', 'decision_ref' => 'Test']);
    $line->save();
    switchWorkHours(false);

    $this->post('/settings', ['setting_key' => 'wh.rate_per_hour', 'value' => '30', 'effective_from' => '2027-02-01', 'decision_ref' => 'GM 1'])->assertNotFound();
    $this->patch("/settings/{$line->id}/withdraw", ['reason' => 'Mistake'])->assertNotFound();

    expect(PolicySetting::query()->where('setting_key', 'wh.rate_per_hour')->current()->count())->toBe(1);

    switchWorkHours(true);
    $this->post('/settings', ['setting_key' => 'wh.rate_per_hour', 'value' => '30', 'effective_from' => '2027-02-01', 'decision_ref' => 'GM 1'])->assertRedirect();
});

it('refuses view-wh-periods while off', function () {
    $treasurer = Contact::factory()->level(AccessLevel::Treasurer)->create();

    expect(Gate::forUser($treasurer)->allows('view-wh-periods'))->toBeTrue();

    switchWorkHours(false);
    expect(Gate::forUser($treasurer)->allows('view-wh-periods'))->toBeFalse();
});

it('shows records made before switching off again after switching on', function () {
    $user = Contact::factory()->level(AccessLevel::Neighbour)->create();
    Entry::factory()->create(['worker_contact_id' => $user->id, 'credit_contact_id' => $user->id, 'work_date' => '2027-01-15', 'hours' => '7.25']);

    $this->actingAs($user)->get('/work-hours')->assertOk()->assertSee('7.25');

    switchWorkHours(false);
    $this->get('/work-hours')->assertNotFound();

    switchWorkHours(true);
    $this->get('/work-hours')->assertOk()->assertSee('7.25');
});

it('defines wh.roles_owing as a work-hours setting', function () {
    expect(app(SettingRegistry::class)->find('wh.roles_owing')->module)->toBe('workhours');
});
