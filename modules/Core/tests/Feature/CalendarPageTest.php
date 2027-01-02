<?php

use Modules\Core\Models\Contact;

beforeEach(fn () => config(['bms.calendar_url' => 'https://calendar.example.test/made-up?iframe=true&view=month']));

function calendarPerson(): Contact
{
    return Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
}

it('shows the calendar in a frame to a resident, with an entry in the menu', function () {
    $this->actingAs(calendarPerson())->get('/calendar')
        ->assertOk()
        ->assertSee('<iframe src="https://calendar.example.test/made-up?iframe=true&amp;view=month" title="Bend calendar"', false);

    $this->get('/')->assertOk()->assertSee('href="/calendar"', false);
});

it('sends a guest to the log-in page and refuses a leaving user', function () {
    $this->get('/calendar')->assertRedirect('/login');

    $this->actingAs(Contact::factory()->leavingUser()->create())->get('/calendar')->assertForbidden();
});

it('allows the calendar\'s site in a frame on this page only', function () {
    $this->actingAs(calendarPerson());
    $policy = fn (string $page): string => (string) $this->get($page)->headers->get('Content-Security-Policy-Report-Only');

    expect($policy('/calendar'))->toContain('frame-src https://challenges.cloudflare.com https://calendar.example.test;')
        ->and($policy('/'))->not->toContain('calendar.example.test');
});

it('leaves the calendar out of the menu and says so on the page when no usable address is set', function (?string $url) {
    config(['bms.calendar_url' => $url]);
    $this->actingAs(calendarPerson());

    $this->get('/')->assertOk()->assertDontSee('href="/calendar"', false);
    $this->get('/calendar')->assertOk()->assertSee('The calendar is not set up on this site yet.')->assertDontSee('<iframe', false);
    $this->artisan('bms:check-config')->expectsOutputToContain('BMS_CALENDAR_URL');
})->with(['none' => [null], 'empty' => [''], 'plain http' => ['http://calendar.example.test/x'], 'a script' => ['javascript:alert(1)']]);
