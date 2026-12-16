<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\Access;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Mail\Invitation;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

const LAST_ADMIN = 'BMS needs at least one system admin.';

/**
 * Two system admins, A and B. B has just been made a user by A in another request, while A's own
 * request, already signed in, still sees A as a system admin: so A is the last one.
 *
 * @return array{0: Contact, 1: Contact} A as signed in (a stale system admin) and B, the last system admin
 */
function lastAdminRace(): array
{
    $a = Contact::factory()->systemAdmin()->create();
    $b = Contact::factory()->systemAdmin()->create();
    test()->actingAs($a);
    // B makes A a user, and commits, while A's request is under way.
    $stored = Contact::query()->findOrFail($a->id);
    $stored->login = LoginKind::User;
    $stored->save();

    return [$a, $b];
}

it('has the named route for setting the flag', function () {
    expect(route('register.contacts.login.flag', ['contact' => 5], false))->toBe('/contacts/5/login');
});

it('lets a system admin make a user a system admin and back, audited', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $target = Contact::factory()->inGroup('residents')->create();
    $this->actingAs($admin);

    $this->post("/contacts/{$target->id}/login", ['login' => 'system_admin'])->assertRedirect("/contacts/{$target->id}");
    expect($target->fresh()->login)->toBe(LoginKind::SystemAdmin);

    $this->post("/contacts/{$target->id}/login", ['login' => 'user'])->assertRedirect("/contacts/{$target->id}");
    expect($target->fresh()->login)->toBe(LoginKind::User);
    $entry = AuditEntry::query()->where('action', 'login_change')->latest('id')->first();
    expect($entry->user_id)->toBe($admin->id)->and($entry->before_values)->toMatchArray(['login' => 'system_admin']);
});

it('lets only a system admin set the flag', function (string $group) {
    Mail::fake();
    $this->actingAs(Contact::factory()->inGroup($group)->create());
    $target = Contact::factory()->create();
    $none = Contact::factory()->withoutLogin()->create();

    $this->post("/contacts/{$target->id}/login", ['login' => 'system_admin'])->assertForbidden();
    $this->post("/contacts/{$target->id}/login", ['login' => 'none'])->assertForbidden();
    $this->post("/contacts/{$none->id}/login", ['login' => 'user'])->assertForbidden();
    expect($target->fresh()->login)->toBe(LoginKind::User)->and($none->fresh()->hasLogin())->toBeFalse();
    Mail::assertNothingSent();
})->with(['finance-team', 'admin-team', 'auditors', 'residents']);

it('lets nobody set their own flag', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    Contact::factory()->systemAdmin()->create();
    $this->actingAs($admin);

    $this->post("/contacts/{$admin->id}/login", ['login' => 'user'])->assertForbidden()->assertSee('You cannot change your own log-in.');
    $this->post("/contacts/{$admin->id}/login", ['login' => 'none'])->assertForbidden();
    expect($admin->fresh()->login)->toBe(LoginKind::SystemAdmin);
});

it('refuses to make the last system admin a user or end their log-in', function (string $kind) {
    [, $b] = lastAdminRace();

    $this->post("/contacts/{$b->id}/login", ['login' => $kind])->assertSessionHasErrors(['login' => LAST_ADMIN]);
    expect($b->fresh()->login)->toBe(LoginKind::SystemAdmin);
    $this->post("/contacts/{$b->id}/login", ['login' => $kind], ['HX-Request' => 'true'])->assertOk()->assertSee(LAST_ADMIN);
    expect($b->fresh()->login)->toBe(LoginKind::SystemAdmin);
})->with(['user', 'none']);

it('refuses to withdraw the last system admin', function () {
    [, $b] = lastAdminRace();

    $this->patch("/contacts/{$b->id}/withdraw", ['reason' => 'Typed twice'])->assertSessionHasErrors(['reason' => LAST_ADMIN]);
    expect($b->fresh()->withdrawn_at)->toBeNull()->and($b->fresh()->login)->toBe(LoginKind::SystemAdmin);
});

it('refuses to switch off the last system admin', function () {
    [, $b] = lastAdminRace();

    $this->patch("/contacts/{$b->id}/switch-off", ['reason' => 'Away'])->assertSessionHasErrors(['reason' => LAST_ADMIN]);
    expect($b->fresh()->active)->toBeTrue();
});

it('lets a system admin make another system admin a user while a second one remains', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $other = Contact::factory()->systemAdmin()->create();
    $this->actingAs($admin);

    $this->post("/contacts/{$other->id}/login", ['login' => 'user'])->assertSessionHasNoErrors();
    expect($other->fresh()->login)->toBe(LoginKind::User);
});

it('gives a log-in with the access groups a system admin picks, in one step', function () {
    Mail::fake();
    StarterGroups::ensureAll();
    $admin = Contact::factory()->systemAdmin()->create();
    $person = Contact::factory()->withoutLogin()->create(['email' => 'pick@example.test']);
    $this->actingAs($admin);

    $this->get("/contacts/{$person->id}")->assertOk()->assertSee('name="groups[]"', false)->assertSee('Residents');
    $this->post("/contacts/{$person->id}/login", ['login' => 'user', 'groups' => ['residents', 'convenors']])
        ->assertRedirect("/contacts/{$person->id}")->assertSessionHasNoErrors();

    expect($person->fresh()->login)->toBe(LoginKind::User);
    expect(app(Access::class)->abilitiesOf($person))->toContain('use-board');
    expect(StarterGroups::ensure('convenors')->members()->where('contact_id', $person->id)->exists())->toBeTrue();
    expect(AuditEntry::query()->where('action', 'invite')->sole()->after_values)->toMatchArray(['groups' => ['convenors', 'residents']]);
    Mail::assertSent(Invitation::class, 1);
    $this->get("/contacts/{$person->id}")->assertSee('Access groups:')->assertSee('Convenors');
});

it('refuses an unknown or withdrawn group when giving a log-in, and gives nothing', function () {
    Mail::fake();
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    $person = Contact::factory()->withoutLogin()->create(['email' => 'pick@example.test']);

    $this->post("/contacts/{$person->id}/login", ['login' => 'user', 'groups' => ['residents', 'no-such-group']])->assertSessionHasErrors('groups');
    expect($person->fresh()->hasLogin())->toBeFalse();
    Mail::assertNothingSent();
});

it('ends a log-in and every membership with it', function () {
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    $target = Contact::factory()->inGroup('residents', 'admin-team')->create();

    $this->post("/contacts/{$target->id}/login", ['login' => 'none'])->assertRedirect();
    expect($target->fresh()->hasLogin())->toBeFalse()->and(app(Access::class)->abilitiesOf($target))->toBe([]);
});

it('refuses access groups sent with the flag of a contact who already has a log-in', function () {
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    $user = Contact::factory()->inNoGroup()->create();
    StarterGroups::ensure('auditors');
    $before = AuditEntry::query()->count();

    $this->post("/contacts/{$user->id}/login", ['login' => 'system_admin', 'groups' => ['auditors']])
        ->assertSessionHasErrors(['groups' => "{$user->name} already has a log-in: change their access groups on the access group pages."]);
    $this->post("/contacts/{$user->id}/login", ['login' => 'system_admin', 'groups' => ['auditors']], ['HX-Request' => 'true'])
        ->assertOk()->assertSee('change their access groups on the access group pages');

    $user->refresh();
    expect($user->login)->toBe(LoginKind::User)
        ->and($user->accessGroups()->count())->toBe(0)
        ->and(AuditEntry::query()->count())->toBe($before);

    // Without groups the flag still changes.
    $this->post("/contacts/{$user->id}/login", ['login' => 'system_admin'])->assertSessionHasNoErrors();
    expect($user->fresh()->login)->toBe(LoginKind::SystemAdmin);
});
