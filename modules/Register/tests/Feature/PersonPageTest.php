<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Mail\Invitation;
use Modules\Core\Mail\LoginEmailChanged;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;

uses(RefreshDatabase::class);

function personUser(AccessLevel $level): Contact
{
    $user = Contact::factory()->level($level)->create();
    test()->actingAs($user);

    return $user;
}

it('turns a neighbour away from a person who is not theirs (403) and shows them themselves', function () {
    $user = personUser(AccessLevel::Neighbour);
    $me = $user;
    $other = Contact::factory()->create();

    $this->get("/register/people/{$me->id}")->assertOk();
    $this->get("/register/people/{$other->id}")->assertForbidden();
    $this->get("/register/people/{$other->id}/edit")->assertForbidden();
    $this->get("/register/people/{$me->id}/edit")->assertForbidden();
    $this->get('/register/people/create')->assertForbidden();
    $this->post("/register/people/{$other->id}/withdraw", ['reason' => 'x'])->assertForbidden();
    $this->post("/register/people/{$other->id}/invite")->assertForbidden();
});

it('shows a person to whoever looks after them', function () {
    $user = personUser(AccessLevel::Neighbour);
    $me = $user;
    $child = Contact::factory()->create(['carer_contact_id' => $me->id, 'first_name' => 'Little', 'last_name' => 'One', 'phone' => '0400 999 999']);

    $this->get("/register/people/{$child->id}")->assertOk()->assertSee('0400 999 999');
    $this->get("/register/people/{$me->id}")->assertOk()->assertSee('Little One');
});

it('shows where they live or lived, what they own and their groups', function () {
    personUser(AccessLevel::Secretary);
    $lot = Lot::factory()->create(['lot_no' => 'L7']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => '7a']);
    $person = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Neighbour']);
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-02-01', 'moved_out' => '2022-03-04']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $person->id, 'owned_from' => '2019-01-01']);
    $parent = Group::factory()->create(['name' => 'Gardens']);
    $team = Group::factory()->create(['name' => 'Compost', 'parent_id' => $parent->id, 'kind' => 'team']);
    GroupMembership::create(['contact_id' => $person->id, 'group_id' => $team->id]);

    $this->get("/register/people/{$person->id}")->assertOk()
        ->assertSee('Made-up Neighbour')->assertSee('7a')->assertSee('Tenant')->assertSee('1 Feb 2020')->assertSee('4 Mar 2022')
        ->assertSee("/register/lots/{$lot->id}", false)->assertSee('Lot L7')->assertSee('Gardens › Compost');
});

it('keeps phone and email from the convenor, and shows them to the bookkeeper and the person', function () {
    $person = Contact::factory()->create(['email' => 'private@example.test', 'phone' => '0400 123 456']);

    personUser(AccessLevel::Convenor);
    $this->get("/register/people/{$person->id}")->assertOk()
        ->assertDontSee('private@example.test')->assertDontSee('0400 123 456');

    personUser(AccessLevel::Bookkeeper);
    $this->get("/register/people/{$person->id}")->assertOk()
        ->assertSee('private@example.test')->assertSee('0400 123 456');

    $this->actingAs($person);
    $this->get("/register/people/{$person->id}")->assertOk()->assertSee('0400 123 456');
});

it('shows a birth date only to the person and to those who may see birth dates', function () {
    $person = Contact::factory()->create(['birth_date' => '1980-04-05']);

    personUser(AccessLevel::Convenor);
    $this->get("/register/people/{$person->id}")->assertDontSee('5 Apr 1980');

    personUser(AccessLevel::Auditor);
    $this->get("/register/people/{$person->id}")->assertSee('5 Apr 1980');

    $this->actingAs($person);
    $this->get("/register/people/{$person->id}")->assertSee('5 Apr 1980');
});

it('shows edit and invite buttons only to those who edit the register', function () {
    $person = Contact::factory()->withoutLogin()->create(['email' => 'a@example.test']);

    personUser(AccessLevel::Bookkeeper);
    $this->get("/register/people/{$person->id}")->assertOk()->assertDontSee('Invite to log in')->assertDontSee('Withdraw this person');

    personUser(AccessLevel::Secretary);
    $this->get("/register/people/{$person->id}")->assertOk()->assertSee('Invite to log in')->assertSee('Withdraw this person');
});

it('adds a person and audits it, masking the birth date', function () {
    $actor = personUser(AccessLevel::Treasurer);

    $response = $this->post('/register/people/create', [
        'first_name' => 'Made-up', 'last_name' => 'Newcomer', 'email' => 'new@example.test', 'phone' => '0400 000 000',
        'address' => '1 Example St', 'birth_date' => '1990-01-02',
    ]);

    $person = Contact::where('last_name', 'Newcomer')->sole();
    $response->assertRedirect("/register/people/{$person->id}");
    expect($person->email)->toBe('new@example.test');
    $entry = AuditEntry::where('subject_id', $person->id)->where('action', 'create')->sole();
    expect(json_encode($entry->after_values))->not->toContain('1990-01-02');
});

it('requires both names', function () {
    personUser(AccessLevel::Secretary);

    $this->post('/register/people/create', ['first_name' => 'Only'])->assertSessionHasErrors('last_name');
    expect(Contact::where('first_name', 'Only')->exists())->toBeFalse();
});

it('warns about a namesake with a link, then lets a second submit through', function () {
    personUser(AccessLevel::Secretary);
    $existing = Contact::factory()->create(['first_name' => 'Sam', 'last_name' => 'Smith']);
    $form = ['first_name' => 'sam', 'last_name' => 'SMITH'];

    $this->from('/register/people/create')->post('/register/people/create', $form)
        ->assertRedirect('/register/people/create');
    expect(Contact::where('last_name', 'Smith')->count())->toBe(1);

    $this->followingRedirects()->from('/register/people/create')->post('/register/people/create', $form)
        ->assertSee("/register/people/{$existing->id}", false)->assertSee('confirm_duplicate', false);
    expect(Contact::where('last_name', 'Smith')->count())->toBe(1);

    $this->post('/register/people/create', $form + ['confirm_duplicate' => '1'])->assertRedirect();
    expect(Contact::where('last_name', 'Smith')->count())->toBe(2);
});

it('does not count a withdrawn namesake', function () {
    personUser(AccessLevel::Secretary);
    Contact::factory()->create(['first_name' => 'Sam', 'last_name' => 'Smith'])->withdraw('Typed twice');

    $this->post('/register/people/create', ['first_name' => 'Sam', 'last_name' => 'Smith']);

    expect(Contact::current()->where('last_name', 'Smith')->count())->toBe(1);
});

it('edits a person in place and keeps the old and new value in the audit trail', function () {
    personUser(AccessLevel::Secretary);
    $person = Contact::factory()->create(['first_name' => 'Old', 'last_name' => 'Name', 'phone' => '111']);

    $this->patch("/register/people/{$person->id}/edit", ['first_name' => 'New', 'last_name' => 'Name', 'phone' => '222'])
        ->assertRedirect("/register/people/{$person->id}");

    expect($person->fresh()->first_name)->toBe('New');
    $entry = AuditEntry::where('subject_id', $person->id)->where('action', 'update')->sole();
    expect($entry->before_values['phone'])->toBe('111')->and($entry->after_values['phone'])->toBe('222');
});

it('ticks and unticks groups; unticking withdraws the membership as Left the group', function () {
    personUser(AccessLevel::Secretary);
    $person = Contact::factory()->create();
    $keep = Group::factory()->create();
    $leave = Group::factory()->create();
    $join = Group::factory()->create();
    $kept = GroupMembership::create(['contact_id' => $person->id, 'group_id' => $keep->id, 'group_role' => 'convenor']);
    $left = GroupMembership::create(['contact_id' => $person->id, 'group_id' => $leave->id]);

    $this->patch("/register/people/{$person->id}/edit", [
        'first_name' => $person->first_name, 'last_name' => $person->last_name, 'groups' => [$keep->id, $join->id],
    ])->assertSessionHasNoErrors();

    expect($kept->fresh()->withdrawn_at)->toBeNull()->and($kept->fresh()->group_role)->toBe('convenor')
        ->and($left->fresh()->withdrawn_at)->not->toBeNull()->and($left->fresh()->withdrawal_reason)->toBe('Left the group')
        ->and($person->memberships()->pluck('group_id')->sort()->values()->all())->toBe(collect([$keep->id, $join->id])->sort()->values()->all());
});

it('withdraws a person with a reason, never deletes', function () {
    personUser(AccessLevel::Secretary);
    $person = Contact::factory()->withoutLogin()->create();

    $this->post("/register/people/{$person->id}/withdraw", ['reason' => ''])->assertSessionHasErrors('reason');
    expect($person->fresh()->withdrawn_at)->toBeNull();

    $this->post("/register/people/{$person->id}/withdraw", ['reason' => 'Added twice'])->assertRedirect('/register');
    expect($person->fresh()->withdrawn_at)->not->toBeNull()->and($person->fresh()->withdrawal_reason)->toBe('Added twice');
    $this->get("/register/people/{$person->id}")->assertNotFound();
});

it('invites a person: gives the same contact a neighbour log-in and sends the Core invitation', function () {
    Mail::fake();
    personUser(AccessLevel::Secretary);
    $person = Contact::factory()->withoutLogin()->create(['first_name' => 'Ann', 'last_name' => 'Lee', 'email' => 'Ann@Example.test']);

    $this->post("/register/people/{$person->id}/invite")->assertRedirect("/register/people/{$person->id}");

    $user = Contact::where('email', 'ann@example.test')->sole();
    expect($user->id)->toBe($person->id)
        ->and($user->access_level)->toBe(AccessLevel::Neighbour)->and($user->name)->toBe('Ann Lee')
        ->and($user->password)->not->toBeNull()->and($user->invited_at)->not->toBeNull();
    Mail::assertSent(Invitation::class, fn ($m) => $m->hasTo('ann@example.test'));
    expect(AuditEntry::where('action', 'invite')->count())->toBe(1);
});

it('refuses to invite without an email, or twice', function () {
    Mail::fake();
    personUser(AccessLevel::Secretary);
    $none = Contact::factory()->withoutLogin()->create(['email' => null]);

    $this->post("/register/people/{$none->id}/invite")->assertSessionHasErrors('email');
    expect($none->fresh()->access_level)->toBe(AccessLevel::None);
    Mail::assertNothingSent();

    $ok = Contact::factory()->withoutLogin()->create(['email' => 'fresh@example.test']);
    $this->post("/register/people/{$ok->id}/invite");
    $this->post("/register/people/{$ok->id}/invite")->assertSessionHasErrors('email');
    Mail::assertSent(Invitation::class, 1);
});

it('refuses to withdraw someone who lives here or owns a lot, until that has ended', function () {
    personUser(AccessLevel::Secretary);
    $person = Contact::factory()->withoutLogin()->create();
    $occupancy = Occupancy::factory()->create(['contact_id' => $person->id, 'moved_out' => null]);

    $this->post("/register/people/{$person->id}/withdraw", ['reason' => 'Mistake'])
        ->assertSessionHasErrors(['reason' => 'Move them out or end the ownership first.']);
    expect($person->fresh()->withdrawn_at)->toBeNull();

    $occupancy->moved_out = '2021-01-01';
    $occupancy->save();
    $owner = LotOwner::factory()->create(['contact_id' => $person->id, 'owned_to' => null]);
    $this->post("/register/people/{$person->id}/withdraw", ['reason' => 'Mistake'])->assertSessionHasErrors('reason');

    $owner->owned_to = '2022-01-01';
    $owner->save();
    $this->post("/register/people/{$person->id}/withdraw", ['reason' => 'Mistake'])->assertSessionHasNoErrors();
    expect($person->fresh()->withdrawn_at)->not->toBeNull();
});

it('withdraws current group memberships with the person', function () {
    personUser(AccessLevel::Secretary);
    $person = Contact::factory()->withoutLogin()->create();
    $m = GroupMembership::create(['contact_id' => $person->id, 'group_id' => Group::factory()->create()->id]);

    $this->post("/register/people/{$person->id}/withdraw", ['reason' => 'Typed twice']);

    expect($m->fresh()->withdrawn_at)->not->toBeNull()->and($m->fresh()->withdrawal_reason)->toBe('Person withdrawn: Typed twice');
});

it('changes the linked log-in email with the person email, and refuses one in use', function () {
    personUser(AccessLevel::Secretary);
    $login = Contact::factory()->level(AccessLevel::Neighbour)->create(['email' => 'old@example.test']);
    Mail::fake();
    Contact::factory()->create(['email' => 'used@example.test']);
    $person = $login;
    $form = ['first_name' => $person->first_name, 'last_name' => $person->last_name];

    $this->patch("/register/people/{$person->id}/edit", $form + ['email' => 'Used@Example.test'])->assertSessionHasErrors('email');
    expect($person->fresh()->email)->toBe('old@example.test')->and($login->fresh()->email)->toBe('old@example.test');

    $this->patch("/register/people/{$person->id}/edit", $form + ['email' => 'New@Example.test'])->assertSessionHasNoErrors();
    expect($person->fresh()->email)->toBe('new@example.test')->and($login->fresh()->email)->toBe('new@example.test');
    expect(AuditEntry::where('action', 'email_change')->count())->toBe(1);
    Mail::assertSent(LoginEmailChanged::class, fn ($m) => $m->hasTo('old@example.test') && $m->newEmail === 'new@example.test');
    Mail::assertSent(LoginEmailChanged::class, 1);
});

it('refuses to move a log-in email once its password is set, whatever the level (ruling G3)', function (AccessLevel $level) {
    Mail::fake();
    personUser(AccessLevel::Secretary);
    $login = Contact::factory()->level($level)->create(['email' => 'theirs@example.test', 'password_set_at' => now()]);
    $person = $login;

    $this->patch("/register/people/{$person->id}/edit", ['first_name' => 'A', 'last_name' => 'B', 'email' => 'taken-over@example.test'])
        ->assertSessionHasErrors(['email' => 'They have already set a password; they change their email on My details.']);
    expect($login->fresh()->email)->toBe('theirs@example.test')->and($person->fresh()->email)->toBe('theirs@example.test');

    // Other details still save when the email is unchanged.
    $this->patch("/register/people/{$person->id}/edit", ['first_name' => 'A', 'last_name' => 'B', 'email' => 'theirs@example.test'])->assertSessionHasNoErrors();
    expect($person->fresh()->first_name)->toBe('A');
    Mail::assertNothingSent();
})->with([AccessLevel::Treasurer, AccessLevel::Secretary, AccessLevel::Auditor, AccessLevel::Neighbour, AccessLevel::HouseSitter]);

it('moves an unused invitation with the register email, at any level, and tells the old address', function (AccessLevel $level) {
    Mail::fake();
    personUser(AccessLevel::Secretary);
    $login = Contact::factory()->level($level)->create(['email' => 'typo@example.test', 'password_set_at' => null]);
    $person = $login;

    $this->patch("/register/people/{$person->id}/edit", ['first_name' => 'A', 'last_name' => 'B', 'email' => 'Right@Example.test'])
        ->assertSessionHasNoErrors();

    expect($login->fresh()->email)->toBe('right@example.test')->and($person->fresh()->email)->toBe('right@example.test');
    Mail::assertSent(LoginEmailChanged::class, fn ($m) => $m->hasTo('typo@example.test') && $m->newEmail === 'right@example.test');
})->with([AccessLevel::Treasurer, AccessLevel::Secretary, AccessLevel::Neighbour]);

it('does not let a demoted officer log-in be taken over by changing the register email', function () {
    Mail::fake();
    personUser(AccessLevel::Secretary);
    $login = Contact::factory()->level(AccessLevel::Treasurer)->create(['email' => 'treasurer@example.test', 'password_set_at' => now()]);
    $person = $login;

    // The level drops to neighbour (by whoever may change levels); the address still is not the register's to move.
    $login->access_level = AccessLevel::Neighbour;
    $login->save();

    $this->patch("/register/people/{$person->id}/edit", ['first_name' => 'A', 'last_name' => 'B', 'email' => 'attacker@example.test'])
        ->assertSessionHasErrors('email');
    expect($login->fresh()->email)->toBe('treasurer@example.test');
    Mail::assertNothingSent();
});

it('refuses to withdraw a person whose log-in is still active', function () {
    personUser(AccessLevel::Secretary);
    $login = Contact::factory()->create(['active' => true]);
    $person = $login;

    $this->post("/register/people/{$person->id}/withdraw", ['reason' => 'Mistake'])
        ->assertSessionHasErrors(['reason' => 'Switch off their log-in on the Log-ins page first.']);
    expect($person->fresh()->withdrawn_at)->toBeNull();

    $login->active = false;
    $login->save();
    $this->post("/register/people/{$person->id}/withdraw", ['reason' => 'Mistake'])->assertSessionHasNoErrors();
    expect($person->fresh()->withdrawn_at)->not->toBeNull();
});

it('sends nothing when giving the log-in fails', function () {
    Mail::fake();
    personUser(AccessLevel::Secretary);
    $person = Contact::factory()->withoutLogin()->create(['email' => 'atomic@example.test']);
    Contact::saving(function (Contact $p) {
        if ($p->isDirty('invited_at')) {
            throw new RuntimeException('Save failed');
        }
    });

    $this->post("/register/people/{$person->id}/invite")->assertServerError();

    expect($person->fresh()->access_level)->toBe(AccessLevel::None)
        ->and($person->fresh()->password)->toBeNull()
        ->and(AuditEntry::where('action', 'invite')->count())->toBe(0);
    Mail::assertNothingSent();
});
