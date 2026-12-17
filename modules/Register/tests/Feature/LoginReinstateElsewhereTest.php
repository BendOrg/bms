<?php

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Logins\InviteUser;
use Modules\Core\Mail\Invitation;
use Modules\Core\Mail\LoginReinstatedElsewhere;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

// A system admin may give a log-in back at an address other than the one its owner last confirmed, with a
// reason; the old address hears of it (#344, the owner's ruling of 17 Dec 2026, overruling part of #319).

/** Someone who once confirmed old@example.test, has no log-in now, and whose email was changed since. */
function reinPerson(array $attributes = []): Contact
{
    return Contact::factory()->withoutLogin()->create($attributes + [
        'email' => 'new@example.test', 'confirmed_email' => 'old@example.test', 'password_set_at' => now()->subYear(),
    ]);
}

it('still refuses without a reason, and the panel shows the confirmed address and asks for one', function () {
    Mail::fake();
    $person = reinPerson();
    $this->actingAs(Contact::factory()->systemAdmin()->create());

    $this->get("/contacts/{$person->id}")->assertOk()
        ->assertSee('They last confirmed old@example.test')
        ->assertSee('name="reinstate_reason"', false);

    foreach ([[], ['reinstate_reason' => '   ']] as $extra) {
        $this->post("/contacts/{$person->id}/login", ['login' => 'user'] + $extra)
            ->assertSessionHasErrors(['login' => 'They last used their log-in at old@example.test. Give the log-in back at that address; once they are in, they can move it to a new one.']);
    }
    expect($person->fresh()->login)->toBe(LoginKind::None)
        ->and(AuditEntry::where('action', 'login_reinstated_elsewhere')->count())->toBe(0);
    Mail::assertNothingSent();
});

it('gives the log-in at the new address with a reason, audits it, tells the old address and invites the new one', function () {
    Mail::fake();
    $person = reinPerson();
    $admin = Contact::factory()->systemAdmin()->create(['first_name' => 'Made-up', 'last_name' => 'Admin']);
    $this->actingAs($admin);

    $this->post("/contacts/{$person->id}/login", ['login' => 'user', 'reinstate_reason' => 'Lost the {old} mailbox'])
        ->assertSessionHasNoErrors()->assertRedirect("/contacts/{$person->id}");

    expect($person->fresh()->login)->toBe(LoginKind::User)
        ->and($person->fresh()->confirmed_email)->toBe('old@example.test');

    $entry = AuditEntry::where('action', 'login_reinstated_elsewhere')->where('subject_id', $person->id)->sole();
    $slots = DB::table('audit_personal')->where('audit_entry_id', $entry->id)->get()->keyBy('slot');
    expect($entry->user_id)->toBe($admin->id)
        ->and($entry->before_values)->toBe(['confirmed_email' => '{old}'])
        ->and($entry->after_values)->toBe(['email' => '{new}', 'reason' => '{reason}'])
        ->and($entry->summary)->not->toContain('Lost the')->not->toContain('example.test')
        ->and($slots['old']->value)->toBe('old@example.test')
        ->and($slots['new']->value)->toBe('new@example.test')
        ->and($slots['reason']->value)->toBe('Lost the (old) mailbox')
        ->and($slots['reason']->contact_id)->toBe($person->id)
        ->and($entry->text())->toContain('old@example.test')->toContain('new@example.test')->toContain('Lost the (old) mailbox');

    Mail::assertSent(LoginReinstatedElsewhere::class, fn (LoginReinstatedElsewhere $m) => $m->hasTo('old@example.test') && ! $m->hasTo('new@example.test')
        && $m->newEmail === 'new@example.test' && $m->by === 'Made-up Admin'
        && str_contains($m->render(), 'The reason they gave: Lost the {old} mailbox'));
    Mail::assertSent(LoginReinstatedElsewhere::class, 1);
    Mail::assertSent(Invitation::class, fn ($m) => $m->hasTo('new@example.test'));
    Mail::assertSent(Invitation::class, 1);
});

it('makes the new address the confirmed one once the person sets a password there', function () {
    Mail::fake();
    $person = reinPerson();
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    $this->post("/contacts/{$person->id}/login", ['login' => 'user', 'reinstate_reason' => 'Lost the old mailbox'])->assertSessionHasNoErrors();
    auth()->logout();
    test()->flushSession();

    $token = Password::broker()->createToken($person->fresh());
    $this->post('/password/set', ['token' => $token, 'email' => 'new@example.test', 'password' => 'a-long-enough-pass', 'password_confirmation' => 'a-long-enough-pass'])
        ->assertSessionHasNoErrors()->assertRedirect('/login');

    expect($person->fresh()->confirmed_email)->toBe('new@example.test');
});

it('refuses anyone but a system admin', function () {
    Mail::fake();
    $person = reinPerson();
    $this->actingAs(Contact::factory()->inGroup('residents')->create());

    $this->post("/contacts/{$person->id}/login", ['login' => 'user', 'reinstate_reason' => 'Lost the old mailbox'])->assertForbidden();

    expect($person->fresh()->login)->toBe(LoginKind::None);
    Mail::assertNothingSent();
});

it('lets nobody give themselves a log-in this way', function () {
    Mail::fake();
    $admin = Contact::factory()->systemAdmin()->create(['email' => 'new@example.test', 'confirmed_email' => 'old@example.test']);
    $this->actingAs($admin);

    $this->post("/contacts/{$admin->id}/login", ['login' => 'system_admin', 'reinstate_reason' => 'Mine'])->assertForbidden();

    expect(AuditEntry::where('action', 'login_reinstated_elsewhere')->count())->toBe(0);
    Mail::assertNothingSent();

    // The service refuses it too, whoever calls it.
    $other = reinPerson(['email' => 'other-new@example.test']);
    expect(fn () => app(InviteUser::class)->giveLogin($other, $other, LoginKind::User, [], 'Mine'))
        ->toThrow(InvalidArgumentException::class);
    expect($other->fresh()->login)->toBe(LoginKind::None);
});

it('does not make someone a system admin in a group that only reads', function () {
    Mail::fake();
    StarterGroups::ensureAll();
    $readOnly = AccessGroup::query()->where('read_only', true)->sole();
    $person = reinPerson();
    $this->actingAs(Contact::factory()->systemAdmin()->create());

    $this->post("/contacts/{$person->id}/login", ['login' => 'system_admin', 'groups' => [$readOnly->key], 'reinstate_reason' => 'Lost the old mailbox'])
        ->assertSessionHasErrors('login');

    expect($person->fresh()->hasLogin())->toBeFalse()
        ->and($readOnly->members()->where('contact_id', $person->id)->exists())->toBeFalse()
        ->and(AuditEntry::where('action', 'login_reinstated_elsewhere')->count())->toBe(0);
    Mail::assertNothingSent();
});

it('audits a notice to the old address that could not be sent', function () {
    config(['mail.default' => 'array']);
    Event::listen(MessageSending::class, function ($event) {
        if ($event->message->getTo()[0]->getAddress() === 'old@example.test') {
            throw new RuntimeException('smtp down');
        }
    });
    $person = reinPerson();
    $this->actingAs(Contact::factory()->systemAdmin()->create());

    $this->post("/contacts/{$person->id}/login", ['login' => 'user', 'reinstate_reason' => 'Lost the old mailbox'])
        ->assertSessionHasNoErrors()->assertRedirect("/contacts/{$person->id}");

    expect($person->fresh()->login)->toBe(LoginKind::User);
    $failed = AuditEntry::where('action', 'email_notice_failed')->where('subject_id', $person->id)->sole();
    expect($failed->text())->toContain('old@example.test')->toContain('RuntimeException')->not->toContain('smtp down');
    expect(AuditEntry::where('action', 'invite_mail_failed')->count())->toBe(0);
});
