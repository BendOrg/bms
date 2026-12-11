<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Logins\ChangeLoginEmail;
use Modules\Core\Logins\InviteUser;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

/** Another log-in takes the address just before this one is saved: after the check, before the write. */
function takeEmailJustBeforeSave(string $email): void
{
    Contact::saving(function () use ($email) {
        if (! DB::table('contacts')->where('email', $email)->exists()) {
            DB::table('contacts')->insert(['first_name' => 'Made-up', 'last_name' => 'Racer', 'access_level' => 'neighbour', 'email' => $email, 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        }
    });
}

it('turns an email taken between the check and the save into the usual message when changing a log-in email', function () {
    Mail::fake();
    $user = Contact::factory()->create(['email' => 'old@example.test']);
    $actor = Contact::factory()->create();
    takeEmailJustBeforeSave('raced@example.test');

    try {
        app(ChangeLoginEmail::class)($user, 'Raced@example.test', $actor);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['email' => ['Another log-in already uses raced@example.test.']]);
    }

    expect($user->email)->toBe('old@example.test')
        ->and($user->fresh()->email)->toBe('old@example.test')
        ->and(AuditEntry::where('action', 'email_change')->count())->toBe(0);
    Mail::assertNothingSent();
});

it('turns an email taken between the check and the save into the usual message when inviting', function () {
    Mail::fake();
    $inviter = Contact::factory()->level(AccessLevel::Secretary)->create();
    takeEmailJustBeforeSave('raced@example.test');

    try {
        app(InviteUser::class)('Made-up', 'Invitee', 'raced@example.test', AccessLevel::Neighbour, $inviter);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['email' => ['Another log-in already uses raced@example.test.']]);
    }

    expect(Contact::where('last_name', 'Invitee')->exists())->toBeFalse()
        ->and(AuditEntry::where('action', 'invite')->count())->toBe(0);
    Mail::assertNothingSent();
});
