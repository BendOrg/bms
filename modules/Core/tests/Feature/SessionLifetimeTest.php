<?php

use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

// A session ends after session_absolute_hours however busy it is (#154); the idle limit is config/session.php.

function lifetimeUser(): Contact
{
    return Contact::factory()->create(['email' => 'busy@example.test', 'password' => 'a-long-enough-pass']);
}

it('ends a busy session once it is session_absolute_hours old', function () {
    $user = lifetimeUser();
    $this->post('/login', ['email' => 'busy@example.test', 'password' => 'a-long-enough-pass'])->assertRedirect('/');
    $hours = config('bms.session_absolute_hours');

    // A request every hour keeps it from idling out, until the absolute limit.
    for ($i = 1; $i < $hours; $i++) {
        $this->travel(1)->hours();
        $this->get('/me')->assertOk();
        $this->assertAuthenticatedAs($user);
    }
    $this->travel(61)->minutes();
    $this->get('/me')->assertRedirect('/login')->assertSessionHasErrors(['email' => 'You were logged in for '.$hours.' hours, so please log in again.']);
    $this->assertGuest();
    expect(AuditEntry::query()->where('action', 'logout_forced')->where('subject_id', $user->id)->count())->toBe(1);

    // Logging in again starts a new count.
    $this->post('/login', ['email' => 'busy@example.test', 'password' => 'a-long-enough-pass'])->assertRedirect('/');
    $this->get('/me')->assertOk();
});

it('sends an htmx request to the log-in page itself', function () {
    lifetimeUser();
    $this->post('/login', ['email' => 'busy@example.test', 'password' => 'a-long-enough-pass']);
    $this->travel(config('bms.session_absolute_hours'))->hours();
    $this->travel(1)->minutes();

    $this->get('/me', ['HX-Request' => 'true'])->assertNoContent()->assertHeader('HX-Redirect', '/login');
    $this->assertGuest();
});

it('counts a session from before the limit from its next request', function () {
    $user = lifetimeUser();
    $this->actingAs($user)->get('/me')->assertOk();
    $this->travel(config('bms.session_absolute_hours') - 1)->hours();
    $this->get('/me')->assertOk();
    $this->travel(2)->hours();
    $this->get('/me')->assertRedirect('/login');
});
