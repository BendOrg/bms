<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

// The recovery over SSH when every system admin is gone: it works on an existing, active log-in.

it('makes an active user a system admin and writes an audit entry saying it was done from the server', function () {
    $user = Contact::factory()->inGroup('residents')->create(['email' => 'user@example.test']);

    $this->artisan('bms:make-system-admin', ['email' => 'User@Example.test'])
        ->expectsOutputToContain('is a system admin')
        ->assertSuccessful();

    expect($user->fresh()->login)->toBe(LoginKind::SystemAdmin);
    $entry = AuditEntry::query()->where('action', 'login_change')->where('subject_id', $user->id)->sole();
    expect($entry->summary)->toContain('from the server')
        ->and($entry->before_values)->toBe(['login' => 'user'])
        ->and($entry->after_values)->toBe(['login' => 'system_admin']);
});

it('tells the user when the log-in is a system admin already, and changes nothing', function () {
    $admin = Contact::factory()->systemAdmin()->create(['email' => 'admin@example.test']);

    $this->artisan('bms:make-system-admin', ['email' => 'admin@example.test'])
        ->expectsOutputToContain('already a system admin')
        ->assertSuccessful();

    expect(AuditEntry::query()->where('action', 'login_change')->where('subject_id', $admin->id)->count())->toBe(0);
});

it('refuses an email nobody has', function () {
    $this->artisan('bms:make-system-admin', ['email' => 'nobody@example.test'])
        ->expectsOutputToContain('No contact has the email nobody@example.test')
        ->assertFailed();
});

it('refuses an organisation', function () {
    $organisation = Contact::factory()->organisation()->create(['email' => 'trust@example.test']);

    $this->artisan('bms:make-system-admin', ['email' => 'trust@example.test'])
        ->expectsOutputToContain('is an organisation')
        ->assertFailed();

    expect($organisation->fresh()->login)->toBe(LoginKind::None);
});

it('refuses a contact without a log-in', function () {
    $contact = Contact::factory()->withoutLogin()->create(['email' => 'nologin@example.test']);

    $this->artisan('bms:make-system-admin', ['email' => 'nologin@example.test'])
        ->expectsOutputToContain('has no log-in')
        ->assertFailed();

    expect($contact->fresh()->login)->toBe(LoginKind::None);
});

it('refuses a leaving user', function () {
    $contact = Contact::factory()->leavingUser()->create(['email' => 'leaving@example.test']);

    $this->artisan('bms:make-system-admin', ['email' => 'leaving@example.test'])
        ->expectsOutputToContain('is a leaving user')
        ->assertFailed();

    expect($contact->fresh()->login)->toBe(LoginKind::LeavingUser);
});

it('refuses a log-in that is switched off', function () {
    $contact = Contact::factory()->inGroup('residents')->create(['email' => 'off@example.test']);
    $contact->active = false;
    $contact->save();

    $this->artisan('bms:make-system-admin', ['email' => 'off@example.test'])
        ->expectsOutputToContain('is switched off')
        ->assertFailed();

    expect($contact->fresh()->login)->toBe(LoginKind::User);
});
