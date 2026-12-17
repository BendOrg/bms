<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Tests\Support\WorkHoursRulesFixture;

// A leaving user and the work-hours pages (#142: moved from Core's LoginsTest).

it('shows a leaving user no links to pages they cannot reach', function () {
    WorkHoursRulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    $former = Contact::factory()->leavingUser()->create();

    $this->actingAs($former)->get('/work-hours')->assertOk()
        ->assertDontSee('href="/work-hours/record"', false)
        ->assertDontSee('href="/work-hours/tasks"', false)
        ->assertDontSee('href="/work-hours/board"', false);
});

it('keeps a leaving user to their own work-hours pages', function (string $method, string $path, int $status) {
    WorkHoursRulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    $former = Contact::factory()->leavingUser()->create();

    $this->actingAs($former)->call($method, $path)->assertStatus($status);
})->with([
    'task lists' => ['GET', '/work-hours/tasks', 403],
    'the job board' => ['GET', '/work-hours/board', 403],
    'recording time' => ['GET', '/work-hours/record', 403],
    'posting time' => ['POST', '/work-hours/record', 403],
    'a paper sheet' => ['GET', '/work-hours/paper/print', 403],
    'my hours' => ['GET', '/work-hours', 200],
]);
