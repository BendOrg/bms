<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Mail\Invitation;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupAbility;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

// The first log-in on an empty production database: nothing else can make one there.

it('creates one invited system admin on an empty system and sends the invitation', function () {
    Mail::fake();

    $this->artisan('bms:first-login', ['email' => 'First.Officer@Example.test', 'first_name' => 'Made-up', 'last_name' => 'Officer'])
        ->expectsConfirmation('Create the starter access groups?', 'no')
        ->expectsOutputToContain('first.officer@example.test')
        ->assertSuccessful();

    $contact = Contact::query()->sole();
    expect($contact->email)->toBe('first.officer@example.test')
        ->and($contact->login)->toBe(LoginKind::SystemAdmin)
        ->and($contact->invited_at)->not->toBeNull()
        ->and($contact->password_set_at)->toBeNull();
    Mail::assertSent(Invitation::class, fn (Invitation $mail) => $mail->hasTo('first.officer@example.test') && str_contains($mail->url, '/password/set/'));
    expect(AuditEntry::query()->where('action', 'create')->where('subject_id', $contact->id)->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'invite')->where('subject_id', $contact->id)->count())->toBe(1);
});

it('refuses once any log-in exists', function () {
    Mail::fake();
    Contact::factory()->inGroup('residents')->create();

    $this->artisan('bms:first-login', ['email' => 'first@example.test', 'first_name' => 'Made-up', 'last_name' => 'Officer'])
        ->expectsOutputToContain('already has a log-in')
        ->assertFailed();

    expect(Contact::query()->count())->toBe(1);
    Mail::assertNothingSent();
});

it('refuses a bad email', function (array $arguments) {
    Mail::fake();

    $this->artisan('bms:first-login', $arguments + ['email' => 'first@example.test', 'first_name' => 'Made-up', 'last_name' => 'Officer'])
        ->assertFailed();

    expect(Contact::query()->count())->toBe(0);
    Mail::assertNothingSent();
})->with([
    'bad email' => [['email' => 'not-an-email']],
]);

it('makes no log-in when the invitation cannot be sent, so it can be run again', function () {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('Made-up mail failure'));

    $this->artisan('bms:first-login', ['email' => 'first@example.test', 'first_name' => 'Made-up', 'last_name' => 'Officer'])
        ->expectsOutputToContain('no log-in was made')
        ->assertFailed();

    expect(Contact::query()->count())->toBe(0);
});

it('creates the seven starter access groups when asked, and the default is yes', function () {
    Mail::fake();

    $this->artisan('bms:first-login', ['email' => 'first@example.test', 'first_name' => 'Made-up', 'last_name' => 'Officer'])
        ->expectsConfirmation('Create the starter access groups?', 'yes')
        ->assertSuccessful();

    expect(AccessGroup::query()->count())->toBe(7)
        ->and(AccessGroup::query()->where('key', 'finance-team')->exists())->toBeTrue();
});

it('creates no access groups when the answer is no', function () {
    Mail::fake();

    $this->artisan('bms:first-login', ['email' => 'first@example.test', 'first_name' => 'Made-up', 'last_name' => 'Officer'])
        ->expectsConfirmation('Create the starter access groups?', 'no')
        ->assertSuccessful();

    expect(AccessGroup::query()->count())->toBe(0);
});

it('does not ask about the starter groups when a group exists already', function () {
    Mail::fake();
    AccessGroup::factory()->create();

    $this->artisan('bms:first-login', ['email' => 'first@example.test', 'first_name' => 'Made-up', 'last_name' => 'Officer'])
        ->assertSuccessful();

    expect(AccessGroup::query()->count())->toBe(1);
});

it('makes all the starter groups or none, and never a group with only some of its ticks', function () {
    // The Admin Team's own tick fails part-way through.
    AccessGroupAbility::creating(function (AccessGroupAbility $row) {
        if ($row->ability === 'receive-task-review-emails') {
            throw new RuntimeException('Made-up failure');
        }
    });

    expect(fn () => StarterGroups::ensure('admin-team'))->toThrow(RuntimeException::class);
    expect(AccessGroup::query()->count())->toBe(0)->and(AccessGroupAbility::query()->count())->toBe(0);

    expect(fn () => StarterGroups::ensureAll())->toThrow(RuntimeException::class);
    expect(AccessGroup::query()->count())->toBe(0)->and(AccessGroupAbility::query()->count())->toBe(0);
});
