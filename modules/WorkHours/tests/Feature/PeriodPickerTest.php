<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

it('opens the chosen period\'s page', function () {
    $user = Contact::factory()->inGroup('admin-team')->create();

    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to=summary')
        ->assertRedirect('/work-hours/periods/2026-07-01/summary');
    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to=overview')
        ->assertRedirect('/work-hours/periods/2026-07-01');
    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to=tasks')
        ->assertRedirect('/work-hours/periods/2026-07-01/tasks');
});

it('refuses a page or period it does not know', function () {
    $user = Contact::factory()->inGroup('admin-team')->create();

    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to=shortfall')->assertNotFound();
    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to=https://evil.example')->assertNotFound();
    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-02&to=summary')->assertNotFound();
    $this->actingAs($user)->get('/work-hours/periods/go?to=summary')->assertNotFound();
});

it('is the summary\'s picker', function () {
    $user = Contact::factory()->inGroup('admin-team')->create();

    $this->actingAs($user)->get('/work-hours/periods/2027-01-01/summary')->assertOk()
        ->assertSee('action="/work-hours/periods/go"', false)
        ->assertSee('name="to" value="summary"', false)
        ->assertSee('<option value="2027-01-01" selected>', false);
});
