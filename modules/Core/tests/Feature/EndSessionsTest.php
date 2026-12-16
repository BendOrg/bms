<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Modules\Core\Logins\ChangeLoginEmail;
use Modules\Core\Logins\EndSessions;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;

uses(RefreshDatabase::class);

/** Puts a made-up open session of the contact in the sessions table. */
function openSession(Contact $c, string $id): void
{
    DB::table('sessions')->insert(['id' => $id, 'user_id' => $c->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()]);
}

/** @return list<string> */
function sessionsOf(Contact $c): array
{
    return DB::table('sessions')->where('user_id', $c->id)->orderBy('id')->pluck('id')->all();
}

it('ends every session of the person, or all but the one kept', function () {
    $person = Contact::factory()->create();
    $other = Contact::factory()->create();
    openSession($person, 'phone');
    openSession($person, 'laptop');
    openSession($other, 'theirs');

    expect(EndSessions::for($person, 'laptop'))->toBe(1)
        ->and(sessionsOf($person))->toBe(['laptop'])
        ->and(EndSessions::for($person))->toBe(1)
        ->and(sessionsOf($person))->toBe([])
        ->and(sessionsOf($other))->toBe(['theirs']);
});

it('ends the sessions when a password is set from a forgot link', function () {
    $person = Contact::factory()->create();
    openSession($person, 'stolen');
    $token = Password::broker()->createToken($person);

    $this->post('/password/set', ['token' => $token, 'email' => $person->email, 'password' => 'a-long-enough-pass', 'password_confirmation' => 'a-long-enough-pass'])
        ->assertRedirect('/login');

    expect(sessionsOf($person))->toBe([]);
});

it('keeps the session a person changes their own password from', function () {
    $person = Contact::factory()->create();
    openSession($person, 'other-browser');
    $this->actingAs($person);
    $session = app('session.store');
    $session->setId(str_repeat('a', 40));
    request()->setLaravelSession($session);
    openSession($person, $session->getId());

    $person->password = 'a-long-enough-pass';
    $person->password_set_at = now();
    $person->save();

    expect(sessionsOf($person))->toBe([$session->getId()]);
});

it('does not end the sessions for a change that is not about the log-in', function () {
    $person = Contact::factory()->create();
    openSession($person, 'phone');

    $person->phone = '0400 000 000';
    $person->save();

    expect(sessionsOf($person))->toBe(['phone']);
});

it('ends the sessions when a system admin resets two-step, so an old session cannot set it up', function () {
    Mail::fake();
    $admin = Contact::factory()->systemAdmin()->create();
    $auditor = Contact::factory()->inGroup('auditors')->create();
    TwoStepLogin::forceCreate(['contact_id' => $auditor->id, 'secret' => 'JBSWY3DPEHPK3PXP', 'confirmed_at' => now()]);
    openSession($auditor, 'intruder');
    openSession($admin, 'admin-elsewhere');

    $this->actingAs($admin)->post("/contacts/{$auditor->id}/two-step/reset", ['reason' => 'Someone is in my account'])->assertRedirect();

    expect(sessionsOf($auditor))->toBe([])
        ->and(sessionsOf($admin))->toBe(['admin-elsewhere']);
});

it('ends the sessions when the log-in email changes', function () {
    Mail::fake();
    $admin = Contact::factory()->systemAdmin()->create();
    $person = Contact::factory()->create();
    openSession($person, 'phone');

    (new ChangeLoginEmail)($person, 'new.address@example.test', $admin);

    expect(sessionsOf($person))->toBe([]);
});

it('ends the sessions when a log-in is switched off', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $person = Contact::factory()->create();
    openSession($person, 'idle');

    $this->actingAs($admin)->patch("/contacts/{$person->id}/switch-off", ['reason' => 'Away'])->assertRedirect();

    expect($person->fresh()->active)->toBeFalse()
        ->and(sessionsOf($person))->toBe([]);
});

it('ends the sessions when the log-in flag changes', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $person = Contact::factory()->inGroup('residents')->create();
    openSession($person, 'phone');

    $this->actingAs($admin)->post("/contacts/{$person->id}/login", ['login' => 'system_admin'])->assertRedirect("/contacts/{$person->id}");

    expect(sessionsOf($person))->toBe([]);
});
