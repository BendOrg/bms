<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Mail\ConfirmAdminLoginEmail;
use Modules\Core\Mail\Invitation;
use Modules\Core\Mail\LoginEmailChangeAsked;
use Modules\Core\Mail\LoginEmailChanged;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Groups\Api\Groups;
use Modules\Groups\Members\GroupMemberships;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Tests\Support\GroupsFixture;

function contactStaff(string $level = 'admin-team'): Contact
{
    // A fixed, unusual last name: a random one is sometimes Smith, which the namesake tests count.
    $user = Contact::factory()->inGroup($level)->create(['last_name' => 'Staffington-Quill']);
    test()->actingAs($user);

    return $user;
}

it('finds contacts by name, organisation and email', function () {
    contactStaff('bookkeepers');
    Contact::factory()->create(['first_name' => 'Annabel', 'last_name' => 'Madeup', 'email' => 'annabel@example.test']);
    Contact::factory()->withoutLogin()->create(['first_name' => 'Bruno', 'last_name' => 'Fakename', 'email' => 'quiet-one@example.test']);
    Contact::factory()->organisation('Made-up Housing Co-op')->create(['first_name' => 'Jane', 'last_name' => 'Smith']);

    $this->get('/contacts?q=annab')->assertOk()->assertSee('Madeup, Annabel')->assertDontSee('Fakename, Bruno');
    $this->get('/contacts?q=quiet-one@')->assertOk()->assertSee('Fakename, Bruno')->assertDontSee('Madeup, Annabel');
    $this->get('/contacts?q=housing')->assertOk()->assertSee('Made-up Housing Co-op (Jane Smith)')->assertSee('Organisation')
        ->assertDontSee('Madeup, Annabel');
    $this->get('/contacts?q=Bruno Fake')->assertOk()->assertSee('Fakename, Bruno');

    // The log-in filter, and the htmx search that answers with the rows only.
    $this->get('/contacts?login=none')->assertOk()->assertSee('Fakename, Bruno')->assertDontSee('Madeup, Annabel');
    $this->get('/contacts?login=user')->assertOk()->assertSee('Madeup, Annabel')->assertDontSee('Fakename, Bruno');
    $this->get('/contacts/search?q=bruno', ['HX-Request' => 'true'])->assertOk()
        ->assertSee('Fakename, Bruno')->assertDontSee('Madeup, Annabel')->assertDontSee('<html', false);
    // A percent sign is a letter, not a wildcard.
    $this->get('/contacts?q=%25')->assertOk()->assertDontSee('Madeup, Annabel');
});

// #333: the answer to an earlier keystroke must not replace a later one, so each search drops the one on its way.
it('lets a new search on the contacts and residents lists replace the one on its way', function () {
    contactStaff('admin-team');

    $contacts = $this->get('/contacts')->assertOk()->getContent();
    $residents = $this->get('/register')->assertOk()->getContent();

    expect(substr_count($contacts, 'hx-sync="closest form:replace"'))->toBe(3)
        ->and($residents)->toContain('hx-sync="this:replace"');
});

// #215: the contact form's fields showed no error of their own, so a refused field was not marked.
it('marks a refused contact field invalid and says why beside it', function () {
    contactStaff('admin-team');

    $html = $this->from('/contacts/create')->followingRedirects()
        ->post('/contacts', ['first_name' => '', 'last_name' => 'Madeup', 'email' => 'not an email'])->assertOk()->getContent();

    expect($html)->toMatch('/<span id="(field-[a-z0-9]+)-error" class="font-semibold text-danger">[^<]+<\/span>\s*<input type="email" name="email"[^>]*aria-describedby="\1-error"[^>]*aria-invalid="true"/')
        ->toMatch('/<input type="text" name="first_name"[^>]*aria-invalid="true"/');
});

it('keeps the contacts list from those who may not see it, and shows the menu link to those who may', function (string $level, bool $sees) {
    $this->actingAs($level === '' ? Contact::factory()->inNoGroup()->create() : Contact::factory()->inGroup($level)->create());

    $this->get('/contacts')->assertStatus($sees ? 200 : 403);
    $this->get('/contacts/search?q=a')->assertStatus($sees ? 200 : 403);
    $home = $this->get('/')->assertOk();
    $sees ? $home->assertSee('href="/contacts"', false) : $home->assertDontSee('href="/contacts"', false);
})->with([
    'treasurer' => ['finance-team', true],
    'secretary' => ['admin-team', true],
    'bookkeeper' => ['bookkeepers', true],
    'auditor' => ['auditors', true],
    'convenor' => ['convenors', false],
    'neighbour' => ['residents', false],
    'house-sitter' => ['house-sitters', false],
    'in no group' => ['', false],
]);

it('shows a contact with their log-in, carers, people they care for and lots', function () {
    test()->actingAs(Contact::factory()->systemAdmin()->create(['last_name' => 'Staffington-Quill']));
    $lot = Lot::factory()->create(['lot_no' => 'L7']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => '7a']);
    $owned = Lot::factory()->create(['lot_no' => 'L9']);
    $person = Contact::factory()->inGroup('convenors')->create([
        'first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => 'neighbour@example.test', 'notes' => 'Prefers a call',
    ]);
    $parent = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Parent']);
    CarerLink::factory()->create(['contact_id' => $person->id, 'carer_contact_id' => $parent->id, 'from' => '2000-01-01']);
    $child = Contact::factory()->child($person)->create(['first_name' => 'Little', 'last_name' => 'One']);
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-02-01']);
    LotOwner::factory()->create(['lot_id' => $owned->id, 'contact_id' => $person->id, 'owned_from' => '2019-01-01']);

    $this->get("/contacts/{$person->id}")->assertOk()
        ->assertSee('Made-up Neighbour')->assertSee('neighbour@example.test')
        ->assertSee('Log-in: User')->assertDontSee('Send a new password link')->assertSee('Switch off')
        ->assertSee('Made-up Parent')->assertSee("/contacts/{$parent->id}", false)
        ->assertSee('Little One')->assertSee("/contacts/{$child->id}", false)
        ->assertSee('Add a carer or parent')
        ->assertSee("/register/lots/{$lot->id}", false)->assertSee('7a')
        ->assertSee("/register/lots/{$owned->id}", false)->assertSee('Lot L9')
        ->assertSee('Prefers a call');
});

it('labels an organisation and shows it no log-in controls', function () {
    contactStaff();
    $org = Contact::factory()->organisation('Made-up Trust')->create(['first_name' => 'Jane', 'last_name' => 'Smith']);

    $this->get('/contacts')->assertOk()->assertSee('Made-up Trust (Jane Smith)')->assertSee('Organisation');
    $this->get("/contacts/{$org->id}")->assertOk()->assertSee('Organisation')
        ->assertDontSee('Give a log-in')->assertDontSee('Send a new password link')->assertDontSee('Switch off')
        ->assertDontSee('name="login"', false);
});

it('keeps notes for staff from the convenor and the person', function () {
    $person = Contact::factory()->create(['notes' => 'Staff-only made-up note']);

    contactStaff('convenors');
    $this->get("/contacts/{$person->id}")->assertOk()->assertDontSee('Staff-only made-up note');
    $this->actingAs($person)->get("/contacts/{$person->id}")->assertOk()->assertDontSee('Staff-only made-up note');
    contactStaff('bookkeepers');
    $this->get("/contacts/{$person->id}")->assertOk()->assertSee('Staff-only made-up note');
});

it('sends an invitation when a system admin gives a contact a log-in', function () {
    Mail::fake();
    $actor = Contact::factory()->systemAdmin()->create();
    $this->actingAs($actor);
    $person = Contact::factory()->withoutLogin()->create(['first_name' => 'Ann', 'last_name' => 'Lee', 'email' => 'Ann@Example.test']);

    $this->get("/contacts/{$person->id}")->assertOk()->assertSee('Give a log-in');
    $this->post("/contacts/{$person->id}/login", ['login' => 'user'])
        ->assertRedirect("/contacts/{$person->id}")->assertSessionHasNoErrors();

    $user = $person->fresh();
    expect($user->login)->toBe(LoginKind::User)->and($user->email)->toBe('ann@example.test')
        ->and($user->password)->not->toBeNull()->and($user->invited_at)->not->toBeNull()->and($user->active)->toBeTrue();
    Mail::assertSent(Invitation::class, fn ($m) => $m->hasTo('ann@example.test'));
    Mail::assertSent(Invitation::class, 1);
    $entry = AuditEntry::where('action', 'invite')->sole();
    expect($entry->user_id)->toBe($actor->id)->and($entry->after_values)->toMatchArray(['login' => 'user']);
    expect(session('status'))->toContain('ann@example.test');

    // A change of kind on an existing log-in sends nothing more.
    $this->post("/contacts/{$person->id}/login", ['login' => 'system_admin'])->assertSessionHasNoErrors();
    Mail::assertSent(Invitation::class, 1);
});

it('refuses a log-in without an email, a new log-in as a leaving user, and an email another log-in uses', function () {
    Mail::fake();
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    $none = Contact::factory()->withoutLogin()->create(['email' => null]);
    Contact::factory()->inGroup('residents')->create(['email' => 'taken@example.test']);
    $shared = Contact::factory()->withoutLogin()->create(['email' => 'taken@example.test']);
    $fresh = Contact::factory()->withoutLogin()->create(['email' => 'fresh@example.test']);

    $this->post("/contacts/{$none->id}/login", ['login' => 'user'])->assertSessionHasErrors(['login' => 'A log-in needs an email.']);
    $this->post("/contacts/{$shared->id}/login", ['login' => 'user'])
        ->assertSessionHasErrors(['login' => 'Another log-in already uses this email.']);
    $this->post("/contacts/{$fresh->id}/login", ['login' => 'leaving_user'])->assertSessionHasErrors('login');
    $this->post("/contacts/{$fresh->id}/login", ['login' => 'treasurer'])->assertSessionHasErrors('login');

    foreach ([$none, $shared, $fresh] as $contact) {
        expect($contact->fresh()->login)->toBe(LoginKind::None);
    }
    Mail::assertNothingSent();
});

it('sends nothing when giving the log-in fails', function () {
    Mail::fake();
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    $person = Contact::factory()->withoutLogin()->create(['email' => 'atomic@example.test']);
    Contact::saving(function (Contact $p) {
        if ($p->isDirty('invited_at')) {
            throw new RuntimeException('Save failed');
        }
    });

    $this->post("/contacts/{$person->id}/login", ['login' => 'user'])->assertServerError();

    expect($person->fresh()->login)->toBe(LoginKind::None)
        ->and($person->fresh()->password)->toBeNull()
        ->and(AuditEntry::where('action', 'invite')->count())->toBe(0);
    Mail::assertNothingSent();
});

it('adds many contacts at once, or none when a line is wrong', function () {
    Mail::fake();
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    StarterGroups::ensure('residents');
    $before = Contact::count();

    $this->get('/contacts/add-many')->assertOk()->assertSee('first name, last name, email, access groups');

    $this->post('/contacts/add-many', ['batch' => "Ann, Lee, ann@example.test, residents\nBob, Ray, bob@example.test, wizard\nCy, Dee, cy@example.test, residents\nDi, Dee, di@example.test"])
        ->assertSessionHasErrors('batch');
    $errors = session('errors')->get('batch');
    expect(implode(' ', $errors))->toContain('Line 2')->toContain('Line 4')->not->toContain('Line 1')->not->toContain('Line 3');
    expect(Contact::count())->toBe($before);
    Mail::assertNothingSent();

    $this->post('/contacts/add-many', ['batch' => "Ann, Lee, Ann@Example.test, residents\nBob, Ray, bob@example.test, Residents\n\nKid, Lee, , none"])
        ->assertRedirect('/contacts')->assertSessionHasNoErrors();

    expect(Contact::count())->toBe($before + 3);
    $ann = Contact::where('email', 'ann@example.test')->sole();
    expect($ann->first_name)->toBe('Ann')->and($ann->last_name)->toBe('Lee')->and($ann->login)->toBe(LoginKind::User);
    expect(Contact::where('email', 'bob@example.test')->sole()->login)->toBe(LoginKind::User);
    $kid = Contact::where('first_name', 'Kid')->sole();
    expect($kid->login)->toBe(LoginKind::None)->and($kid->email)->toBeNull()->and($kid->password)->toBeNull();
    // Only a log-in sends the invitation.
    Mail::assertSent(Invitation::class, 2);
    expect(AuditEntry::where('action', 'invite')->count())->toBe(2);
});

it('refuses changing your own log-in', function () {
    $actor = Contact::factory()->systemAdmin()->inGroup('admin-team')->create();
    $this->actingAs($actor);

    $this->post("/contacts/{$actor->id}/login", ['login' => 'user'])->assertForbidden();
    $this->post("/contacts/{$actor->id}/login", ['login' => 'none'], ['HX-Request' => 'true'])->assertForbidden();
    $this->patch("/contacts/{$actor->id}/edit", ['first_name' => $actor->first_name, 'last_name' => $actor->last_name, 'login' => 'user'])
        ->assertSessionHasNoErrors();
    expect($actor->fresh()->login)->toBe(LoginKind::SystemAdmin);
    // Their own page shows the log-in, not a control to change it.
    $this->get("/contacts/{$actor->id}")->assertOk()->assertSee('Log-in: System admin')
        ->assertDontSee('Make a user')->assertDontSee('End the log-in');
});

it('lets the auditor read contacts and change nothing', function () {
    Mail::fake();
    $auditor = contactStaff('auditors');
    $target = Contact::factory()->inGroup('residents')->create(['first_name' => 'Made-up', 'last_name' => 'Target', 'phone' => '0400 111 222']);
    $none = Contact::factory()->withoutLogin()->create(['email' => 'none@example.test']);
    $child = Contact::factory()->withoutLogin()->create();
    $link = CarerLink::factory()->create(['contact_id' => $child->id, 'carer_contact_id' => $target->id, 'from' => '2020-01-01']);

    $this->get('/contacts')->assertOk()->assertSee('Target, Made-up')->assertDontSee('Add a contact')->assertDontSee('Add many');
    $this->get("/contacts/{$target->id}")->assertOk()->assertSee('0400 111 222')
        ->assertDontSee('Make a system admin')->assertDontSee('Switch off')->assertDontSee('Send a new password link')
        ->assertDontSee('Edit details')->assertDontSee('Withdraw this contact');
    $this->get("/contacts/{$none->id}")->assertOk()->assertDontSee('Give a log-in');
    $this->get("/contacts/{$child->id}")->assertOk()->assertDontSee('Add a carer or parent');

    $this->get('/contacts/create')->assertForbidden();
    $this->get('/contacts/add-many')->assertForbidden();
    $this->get("/contacts/{$target->id}/edit")->assertForbidden();
    $this->post('/contacts', ['first_name' => 'X', 'last_name' => 'Y'])->assertForbidden();
    $this->post('/contacts/add-many', ['batch' => 'X, Y, x@example.test, none'])->assertForbidden();
    $this->patch("/contacts/{$target->id}/edit", ['first_name' => 'X', 'last_name' => 'Y'])->assertForbidden();
    $this->patch("/contacts/{$target->id}/withdraw", ['reason' => 'x'])->assertForbidden();
    $this->post("/contacts/{$target->id}/login", ['login' => 'system_admin'])->assertForbidden();
    $this->post("/contacts/{$none->id}/login", ['login' => 'user'])->assertForbidden();
    $this->patch("/contacts/{$target->id}/switch-off", ['reason' => 'x'])->assertForbidden();
    $this->patch("/contacts/{$target->id}/switch-on")->assertForbidden();
    $this->post("/contacts/{$child->id}/carers", ['carer_contact_id' => $auditor->id, 'from' => '2027-01-01'])->assertForbidden();
    $this->post("/register/carer-links/{$link->id}/end", ['to' => '2027-01-20'])->assertForbidden();

    $target->refresh();
    expect($target->first_name)->toBe('Made-up')->and($target->login)->toBe(LoginKind::User)->and($target->active)->toBeTrue()
        ->and($target->withdrawn_at)->toBeNull()->and($none->fresh()->login)->toBe(LoginKind::None)
        ->and(Contact::where('first_name', 'X')->exists())->toBeFalse()->and(CarerLink::count())->toBe(1);
    Mail::assertNothingSent();
});

// Moved over from the register's person page.

it('turns a neighbour away from a contact who is not theirs (403) and shows them themselves', function () {
    $me = contactStaff('residents');
    $other = Contact::factory()->create();

    $this->get("/contacts/{$me->id}")->assertOk();
    $this->get("/contacts/{$other->id}")->assertForbidden();
    $this->get("/contacts/{$other->id}/edit")->assertForbidden();
    $this->get("/contacts/{$me->id}/edit")->assertForbidden();
    $this->get('/contacts/create')->assertForbidden();
    $this->patch("/contacts/{$other->id}/withdraw", ['reason' => 'x'])->assertForbidden();
    $this->post("/contacts/{$other->id}/login", ['login' => 'user'])->assertForbidden();
});

it('shows a contact to whoever looks after them', function () {
    $me = contactStaff('residents');
    $child = Contact::factory()->caredForBy($me)->create(['first_name' => 'Little', 'last_name' => 'One', 'phone' => '0400 999 999']);

    $this->get("/contacts/{$child->id}")->assertOk()->assertSee('0400 999 999');
    $this->get("/contacts/{$me->id}")->assertOk()->assertSee('Little One');
});

it('shows where they live or lived, what they own and their groups', function () {
    contactStaff();
    $lot = Lot::factory()->create(['lot_no' => 'L7']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => '7a']);
    $person = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Neighbour']);
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-02-01', 'moved_out' => '2022-03-04']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $person->id, 'owned_from' => '2019-01-01']);
    $parent = Group::factory()->create(['name' => 'Gardens']);
    $team = Group::factory()->create(['name' => 'Compost', 'parent_id' => $parent->id, 'kind' => 'team']);
    GroupMembership::factory()->create(['contact_id' => $person->id, 'group_id' => $team->id]);

    $this->get("/contacts/{$person->id}")->assertOk()
        ->assertSee('Made-up Neighbour')->assertSee('7a')->assertSee('Tenant')->assertSee('1 Feb 2020')->assertSee('4 Mar 2022')
        ->assertSee("/register/lots/{$lot->id}", false)->assertSee('Lot L7')->assertSee('Gardens › Compost');
});

it('keeps phone and email from the convenor, and shows them to the bookkeeper and the person', function () {
    $person = Contact::factory()->create(['email' => 'private@example.test', 'phone' => '0400 123 456']);

    contactStaff('convenors');
    $this->get("/contacts/{$person->id}")->assertOk()
        ->assertDontSee('private@example.test')->assertDontSee('0400 123 456');

    contactStaff('bookkeepers');
    $this->get("/contacts/{$person->id}")->assertOk()
        ->assertSee('private@example.test')->assertSee('0400 123 456');

    $this->actingAs($person);
    $this->get("/contacts/{$person->id}")->assertOk()->assertSee('0400 123 456');
});

it('shows no date of birth on the contact page, My details or the welcome page', function () {
    $person = Contact::factory()->create(['details_confirmed_at' => null]);

    contactStaff('auditors');
    $this->get("/contacts/{$person->id}")->assertOk()->assertDontSee('Birth date')->assertDontSee('Date of birth');

    $this->actingAs($person);
    $this->get('/me')->assertOk()->assertSee('Welcome to the new BMS!')->assertDontSee('Birth date')->assertDontSee('Date of birth');
    $person->forceFill(['details_confirmed_at' => now()])->save();
    $this->get('/me')->assertOk()->assertDontSee('Birth date')->assertDontSee('Date of birth');
});

it('shows the edit, log-in and withdraw controls only to those who edit the register', function () {
    $person = Contact::factory()->withoutLogin()->create(['email' => 'a@example.test']);

    contactStaff('bookkeepers');
    $this->get("/contacts/{$person->id}")->assertOk()->assertDontSee('Give a log-in')->assertDontSee('Withdraw this contact')->assertDontSee('Edit details');

    contactStaff('admin-team');
    $this->get("/contacts/{$person->id}")->assertOk()->assertDontSee('Give a log-in')->assertSee('Withdraw this contact')->assertSee('Edit details');

    $this->actingAs(Contact::factory()->systemAdmin()->create());
    $this->get("/contacts/{$person->id}")->assertOk()->assertSee('Give a log-in')->assertSee('Withdraw this contact')->assertSee('Edit details');
    $this->get('/contacts/create')->assertOk()->assertSee('Give them one on their page once they are added.');
});

it('adds a contact without a log-in and audits it', function () {
    contactStaff('finance-team');

    $this->get('/contacts/create')->assertOk()->assertSee('Organisation name')
        ->assertSee('ask a system admin once they are added')->assertDontSee('Give them one on their page');
    $response = $this->post('/contacts', [
        'first_name' => 'Made-up', 'last_name' => 'Newcomer', 'email' => 'New@Example.test', 'phone' => '0400 000 000',
        'address' => '1 Example St', 'notes' => 'Met at the gate',
    ]);

    $person = Contact::where('last_name', 'Newcomer')->sole();
    $response->assertRedirect("/contacts/{$person->id}");
    expect($person->email)->toBe('new@example.test')->and($person->hasLogin())->toBeFalse()->and($person->notes)->toBe('Met at the gate');
    expect(AuditEntry::where('subject_type', Contact::class)->where('subject_id', $person->id)->where('action', 'create')->count())->toBe(1);
});

it('adds an organisation contact', function () {
    contactStaff();

    $this->post('/contacts', ['organisation_name' => ' Made-up Trust ', 'first_name' => 'Jane', 'last_name' => 'Smith', 'email' => 'trust@example.test'])
        ->assertSessionHasNoErrors();

    $org = Contact::where('last_name', 'Smith')->sole();
    expect($org->organisation_name)->toBe('Made-up Trust')->and($org->isOrganisation())->toBeTrue()->and($org->hasLogin())->toBeFalse();
});

it('requires both names', function () {
    contactStaff();

    $this->post('/contacts', ['first_name' => 'Only'])->assertSessionHasErrors('last_name');
    expect(Contact::where('first_name', 'Only')->exists())->toBeFalse();
});

it('warns about a namesake with a link, then lets a second submit through', function () {
    contactStaff();
    $existing = Contact::factory()->create(['first_name' => 'Sam', 'last_name' => 'Smith']);
    $form = ['first_name' => 'sam', 'last_name' => 'SMITH'];

    $this->from('/contacts/create')->post('/contacts', $form)->assertRedirect('/contacts/create');
    expect(Contact::where('last_name', 'Smith')->count())->toBe(1);

    $this->followingRedirects()->from('/contacts/create')->post('/contacts', $form)
        ->assertSee("/contacts/{$existing->id}", false)->assertSee('confirm_duplicate', false);
    expect(Contact::where('last_name', 'Smith')->count())->toBe(1);

    $this->post('/contacts', $form + ['confirm_duplicate' => '1'])->assertRedirect();
    expect(Contact::where('last_name', 'Smith')->count())->toBe(2);
});

it('does not count a withdrawn namesake', function () {
    contactStaff();
    Contact::factory()->create(['first_name' => 'Sam', 'last_name' => 'Smith'])->withdraw('Typed twice');

    $this->post('/contacts', ['first_name' => 'Sam', 'last_name' => 'Smith']);

    expect(Contact::current()->where('last_name', 'Smith')->count())->toBe(1);
});

it('edits a contact in place and keeps the old and new value in the audit trail', function () {
    contactStaff();
    $person = Contact::factory()->create(['first_name' => 'Old', 'last_name' => 'Name', 'phone' => '111']);

    $this->get("/contacts/{$person->id}/edit")->assertOk()->assertSee('Notes');
    $this->patch("/contacts/{$person->id}/edit", ['first_name' => 'New', 'last_name' => 'Name', 'phone' => '222', 'notes' => 'Changed'])
        ->assertRedirect("/contacts/{$person->id}");

    $person->refresh();
    expect($person->first_name)->toBe('New')->and($person->notes)->toBe('Changed');
    $entry = AuditEntry::where('subject_type', Contact::class)->where('subject_id', $person->id)->where('action', 'update')->sole();
    expect($entry->beforeShown()['phone'])->toBe('111')->and($entry->afterShown()['phone'])->toBe('222');
});

it('ignores a posted birth date and saves the rest', function () {
    contactStaff();
    $person = Contact::factory()->create(['phone' => '111']);

    $this->patch("/contacts/{$person->id}/edit", ['first_name' => $person->first_name, 'last_name' => $person->last_name, 'phone' => '333', 'birth_date' => '2000-01-01'])
        ->assertRedirect("/contacts/{$person->id}")->assertSessionHasNoErrors();

    expect($person->fresh()->phone)->toBe('333');
});

it('renames an organisation, and refuses to make a contact with a log-in an organisation', function () {
    contactStaff();
    $org = Contact::factory()->organisation('Old Trust')->create(['first_name' => 'Jane', 'last_name' => 'Smith']);
    $login = Contact::factory()->inGroup('residents')->create();

    $this->patch("/contacts/{$org->id}/edit", ['organisation_name' => 'New Trust', 'first_name' => 'Joe', 'last_name' => 'Bloggs'])->assertSessionHasNoErrors();
    expect($org->fresh()->name)->toBe('New Trust (Joe Bloggs)');

    $this->patch("/contacts/{$login->id}/edit", ['organisation_name' => 'Sneaky Trust', 'first_name' => 'A', 'last_name' => 'B', 'email' => $login->email])
        ->assertSessionHasErrors('organisation_name');
    expect($login->fresh()->organisation_name)->toBeNull();
});

it('ticks and unticks groups; unticking ends the membership today', function () {
    contactStaff();
    $person = Contact::factory()->create();
    $keep = Group::factory()->create();
    $leave = Group::factory()->create();
    $join = Group::factory()->create();
    GroupsFixture::convenor($keep, $person);
    $kept = GroupMembership::query()->where('contact_id', $person->id)->sole();
    $left = GroupMembership::factory()->create(['contact_id' => $person->id, 'group_id' => $leave->id]);

    $this->patch("/contacts/{$person->id}/edit", [
        'first_name' => $person->first_name, 'last_name' => $person->last_name, 'groups' => [$keep->id, $join->id],
    ])->assertSessionHasNoErrors();

    expect($kept->fresh()->until_date)->toBeNull()->and(app(Groups::class)->convenes($person->id, $keep))->toBeTrue()
        ->and($left->fresh()->withdrawn_at)->toBeNull()->and($left->fresh()->until_date?->toDateString())->toBe(now()->toDateString())
        ->and(GroupMemberships::groupIds($person))->toBe(collect([$keep->id, $join->id])->sort()->values()->all());
    $this->get("/contacts/{$person->id}")->assertSee('(convenor)');
});

it('lets only someone who manages every group\'s members set groups on the contact page', function () {
    $this->actingAs(GroupsFixture::officerWithout('manage-any-group-members'));
    $person = Contact::factory()->create();
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $land = GroupsFixture::focusGroup('Land');
    GroupsFixture::member($team, $person);

    $this->get("/contacts/{$person->id}/edit")->assertOk()->assertDontSee('name="groups[]"', false)->assertSee('Built Environment › Greywater');
    $this->patch("/contacts/{$person->id}/edit", [
        'first_name' => $person->first_name, 'last_name' => 'Renamed', 'groups' => [$land->id],
    ])->assertSessionHasNoErrors();

    expect($person->fresh()->last_name)->toBe('Renamed')->and(GroupMemberships::groupIds($person))->toBe([$team->id]);
});

it('keeps a role holder in the group on the contact page unless the editor may end roles', function () {
    $person = Contact::factory()->create();
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    GroupsFixture::convenor($team, $person);
    $form = ['first_name' => $person->first_name, 'last_name' => $person->last_name, 'groups' => []];

    $this->actingAs(GroupsFixture::officerWithout('manage-group-roles'))->patch("/contacts/{$person->id}/edit", $form)
        ->assertSessionHasErrors(['membership' => 'They have a role in this group. An officer has to end that role first.']);
    expect(GroupMemberships::groupIds($person))->toBe([$team->id]);

    $this->actingAs(GroupsFixture::officer('finance-team'))->patch("/contacts/{$person->id}/edit", $form)->assertSessionHasNoErrors();
    expect(GroupMemberships::groupIds($person))->toBe([])
        ->and(GroupRole::open()->where('contact_id', $person->id)->exists())->toBeFalse();
});

it('offers no tick for the committee, and accepts a waiting request when its group is ticked', function () {
    Mail::fake();
    contactStaff();
    $person = Contact::factory()->create();
    $cc = GroupsFixture::committee();
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $request = GroupMembership::factory()->create(['contact_id' => $person->id, 'group_id' => $team->id, 'state' => 'requested']);

    $this->get("/contacts/{$person->id}/edit")->assertOk()->assertSee('name="groups[]" value="'.$team->id.'"', false)->assertDontSee('name="groups[]" value="'.$cc->id.'"', false);
    $this->patch("/contacts/{$person->id}/edit", [
        'first_name' => $person->first_name, 'last_name' => $person->last_name, 'groups' => [$team->id],
    ])->assertSessionHasNoErrors();

    expect($request->fresh()->accepted_by)->toBe(auth()->id())
        ->and(GroupMembership::query()->where('contact_id', $person->id)->count())->toBe(1)
        ->and(GroupMemberships::groupIds($person))->toBe([$team->id]);
});

it('withdraws a contact with a reason, never deletes', function () {
    contactStaff();
    $person = Contact::factory()->withoutLogin()->create();

    $this->patch("/contacts/{$person->id}/withdraw", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->patch("/contacts/{$person->id}/withdraw", ['reason' => '   '])->assertSessionHasErrors('reason');
    expect($person->fresh()->withdrawn_at)->toBeNull();

    $this->patch("/contacts/{$person->id}/withdraw", ['reason' => 'Added twice'])->assertRedirect('/contacts');
    expect($person->fresh()->withdrawn_at)->not->toBeNull()->and($person->fresh()->withdrawal_reason)->toBe('Added twice');
    // Only an officer who removes personal data still opens it, and only for that (#76).
    $this->get("/contacts/{$person->id}")->assertOk()->assertSee('Only their data can still be removed here.');
    $this->get("/contacts/{$person->id}/edit")->assertNotFound();
});

it('refuses to withdraw someone who lives here or owns a lot, until that has ended', function () {
    contactStaff();
    $person = Contact::factory()->withoutLogin()->create();
    $occupancy = Occupancy::factory()->create(['contact_id' => $person->id, 'moved_out' => null]);

    $this->patch("/contacts/{$person->id}/withdraw", ['reason' => 'Mistake'])
        ->assertSessionHasErrors(['reason' => 'Move them out or end the ownership first.']);
    expect($person->fresh()->withdrawn_at)->toBeNull();

    $occupancy->moved_out = '2021-01-01';
    $occupancy->save();
    $owner = LotOwner::factory()->create(['contact_id' => $person->id, 'owned_to' => null]);
    $this->patch("/contacts/{$person->id}/withdraw", ['reason' => 'Mistake'])->assertSessionHasErrors('reason');

    $owner->owned_to = '2022-01-01';
    $owner->save();
    $this->patch("/contacts/{$person->id}/withdraw", ['reason' => 'Mistake'])->assertSessionHasNoErrors();
    expect($person->fresh()->withdrawn_at)->not->toBeNull();
});

it('withdraws current group memberships with the contact', function () {
    contactStaff();
    $person = Contact::factory()->withoutLogin()->create();
    $m = GroupMembership::factory()->create(['contact_id' => $person->id]);

    $this->patch("/contacts/{$person->id}/withdraw", ['reason' => 'Typed twice']);

    expect($m->fresh()->withdrawn_at)->not->toBeNull()->and($m->fresh()->withdrawal_reason)->toBe('Person withdrawn: Typed twice');
});

it('lets only a system admin withdraw a contact whose log-in is on, ending the log-in in the same step', function () {
    contactStaff();
    $person = Contact::factory()->inGroup('residents')->create(['active' => true]);

    $this->get("/contacts/{$person->id}")->assertOk()->assertDontSee('Withdraw this contact')->assertSee('a system admin withdraws them');
    $this->patch("/contacts/{$person->id}/withdraw", ['reason' => 'Mistake'])->assertForbidden();
    expect($person->fresh()->withdrawn_at)->toBeNull();

    $this->actingAs(Contact::factory()->systemAdmin()->create());
    $this->patch("/contacts/{$person->id}/withdraw", ['reason' => 'Mistake'])->assertSessionHasNoErrors();

    expect($person->fresh()->withdrawn_at)->not->toBeNull()->and($person->fresh()->login)->toBe(LoginKind::None)
        ->and(AuditEntry::where('action', 'login_change')->where('subject_id', $person->id)->count())->toBe(1)
        ->and(AccessGroupMember::query()->current()->where('contact_id', $person->id)->exists())->toBeFalse();
});

it('changes the log-in email with the contact email, and refuses one in use', function () {
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    $person = Contact::factory()->inGroup('residents')->create(['email' => 'old@example.test']);
    Mail::fake();
    Contact::factory()->create(['email' => 'used@example.test']);
    $form = ['first_name' => $person->first_name, 'last_name' => $person->last_name];

    $this->patch("/contacts/{$person->id}/edit", $form + ['email' => 'Used@Example.test'])->assertSessionHasErrors('email');
    expect($person->fresh()->email)->toBe('old@example.test');

    $this->patch("/contacts/{$person->id}/edit", $form + ['email' => 'New@Example.test'])->assertSessionHasNoErrors();
    expect($person->fresh()->email)->toBe('new@example.test');
    expect(AuditEntry::where('action', 'email_change')->count())->toBe(1);
    Mail::assertSent(LoginEmailChanged::class, fn ($m) => $m->hasTo('old@example.test') && $m->newEmail === 'new@example.test');
    Mail::assertSent(LoginEmailChanged::class, 1);
});

it('refuses to move a log-in email once its password is set, whatever the level (ruling G3)', function (string $level) {
    Mail::fake();
    contactStaff();
    $person = Contact::factory()->inGroup($level)->create(['email' => 'theirs@example.test', 'password_set_at' => now()]);

    $this->patch("/contacts/{$person->id}/edit", ['first_name' => 'A', 'last_name' => 'B', 'email' => 'taken-over@example.test'])
        ->assertSessionHasErrors(['email' => 'They have already set a password; they change their email on My details.']);
    expect($person->fresh()->email)->toBe('theirs@example.test');

    // Other details still save when the email is unchanged.
    $this->patch("/contacts/{$person->id}/edit", ['first_name' => 'A', 'last_name' => 'B', 'email' => 'theirs@example.test'])->assertSessionHasNoErrors();
    expect($person->fresh()->first_name)->toBe('A');
    Mail::assertNothingSent();
})->with(['finance-team', 'admin-team', 'auditors', 'residents', 'house-sitters']);

it('lets a system admin ask to move a log-in email after the password is set, with a reason (#313, #316)', function () {
    Mail::fake();
    $admin = Contact::factory()->systemAdmin()->create();
    $this->actingAs($admin);
    $person = Contact::factory()->inGroup('residents')->create(['email' => 'theirs@example.test', 'password_set_at' => now()]);
    DB::table('sessions')->insert(['id' => 'made-up-session', 'user_id' => $person->id, 'ip_address' => '10.0.0.1', 'payload' => '', 'last_activity' => time()]);
    $form = ['first_name' => $person->first_name, 'last_name' => $person->last_name, 'email' => 'New@Example.test'];

    // The page offers it, in place of the message for everyone else.
    $this->get("/contacts/{$person->id}/edit")->assertOk()
        ->assertSee('Reason for changing their log-in email')->assertDontSee('they change their email on My details')
        ->assertSee('in the mails to the old and the new address');

    // A reason is required.
    foreach (['', '   '] as $blank) {
        $this->patch("/contacts/{$person->id}/edit", $form + ['email_reason' => $blank])
            ->assertSessionHasErrors(['email_reason' => 'Give a reason for changing their log-in email.']);
    }
    $this->patch("/contacts/{$person->id}/edit", $form)->assertSessionHasErrors('email_reason');
    expect($person->fresh()->email)->toBe('theirs@example.test');
    Mail::assertNothingSent();

    // The same checks as everywhere: another log-in's address is refused.
    Contact::factory()->create(['email' => 'used@example.test']);
    $this->patch("/contacts/{$person->id}/edit", ['email' => 'used@example.test', 'email_reason' => 'Asked by phone'] + $form)
        ->assertSessionHasErrors('email');
    expect($person->fresh()->email)->toBe('theirs@example.test');
    Mail::assertNothingSent();

    $this->patch("/contacts/{$person->id}/edit", $form + ['email_reason' => 'Asked at the {ip} office'])
        ->assertSessionHasNoErrors()->assertRedirect("/contacts/{$person->id}")
        ->assertSessionHas('status', fn ($s) => str_contains($s, 'once they confirm it'));

    // Nothing changes until they confirm at the new address (#316): their sessions stay, both addresses hear of the request.
    expect($person->fresh()->email)->toBe('theirs@example.test')->and($person->fresh()->login_email)->toBe('theirs@example.test')
        ->and(AuditEntry::where('action', 'email_change')->count())->toBe(0)
        ->and(AuditEntry::where('action', 'email_change_asked')->where('subject_id', $person->id)->count())->toBe(1);
    Mail::assertSent(ConfirmAdminLoginEmail::class, fn ($m) => $m->hasTo('new@example.test') && $m->reason === 'Asked at the {ip} office');
    Mail::assertSent(LoginEmailChangeAsked::class, fn ($m) => $m->hasTo('theirs@example.test') && $m->reason === 'Asked at the {ip} office');
    Mail::assertNotSent(LoginEmailChanged::class);
    Mail::assertNotSent(Invitation::class);
    expect(DB::table('sessions')->where('user_id', $person->id)->count())->toBe(1);
});

it('never lets a system admin move their own log-in email on the contact page (#313)', function () {
    Mail::fake();
    $admin = Contact::factory()->systemAdmin()->create(['email' => 'mine@example.test', 'password_set_at' => now()]);
    $this->actingAs($admin);

    $this->get("/contacts/{$admin->id}/edit")->assertOk()
        ->assertSee('You change your own log-in email on My details.')->assertDontSee('Reason for changing their log-in email');
    $this->patch("/contacts/{$admin->id}/edit", ['first_name' => 'A', 'last_name' => 'B', 'email' => 'other@example.test', 'email_reason' => 'Mine'])
        ->assertSessionHasErrors(['email' => 'You change your own log-in email on My details.']);

    expect($admin->fresh()->email)->toBe('mine@example.test')
        ->and(AuditEntry::where('action', 'email_change')->count())->toBe(0);
    Mail::assertNothingSent();
});

it('shows everyone but a system admin the My details message, and ignores a reason they send (#313)', function () {
    Mail::fake();
    contactStaff();
    $person = Contact::factory()->inGroup('residents')->create(['email' => 'theirs@example.test', 'password_set_at' => now()]);

    $this->get("/contacts/{$person->id}/edit")->assertOk()
        ->assertSee('They have already set a password; they change their email on My details.')
        ->assertDontSee('Reason for changing their log-in email');
    $this->patch("/contacts/{$person->id}/edit", ['first_name' => 'A', 'last_name' => 'B', 'email' => 'taken-over@example.test', 'email_reason' => 'Because'])
        ->assertSessionHasErrors(['email' => 'They have already set a password; they change their email on My details.']);

    expect($person->fresh()->email)->toBe('theirs@example.test');
    Mail::assertNothingSent();
});

it('moves an unused invitation with the contact email, at any level, and tells the old address', function (string $level) {
    Mail::fake();
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    $person = Contact::factory()->inGroup($level)->create(['email' => 'typo@example.test', 'password_set_at' => null]);

    $this->patch("/contacts/{$person->id}/edit", ['first_name' => 'A', 'last_name' => 'B', 'email' => 'Right@Example.test'])
        ->assertSessionHasNoErrors();

    expect($person->fresh()->email)->toBe('right@example.test');
    Mail::assertSent(LoginEmailChanged::class, fn ($m) => $m->hasTo('typo@example.test') && $m->newEmail === 'right@example.test'
        && $m->reason === null && ! str_contains($m->render(), 'The reason they gave'));
})->with(['finance-team', 'admin-team', 'residents']);

it('lets only a system admin move an unused invitation to another address', function (string $kind) {
    Mail::fake();
    $staff = contactStaff();
    $person = $kind === 'system_admin'
        ? Contact::factory()->systemAdmin()->create(['email' => 'invited@example.test', 'password_set_at' => null])
        : Contact::factory()->inGroup('residents')->create(['email' => 'invited@example.test', 'password_set_at' => null]);
    $form = ['first_name' => 'A', 'last_name' => 'B', 'email' => 'someone-else@example.test'];

    // The Admin Team edits the register, but the address decides who gets the log-in.
    $this->patch("/contacts/{$person->id}/edit", $form)->assertForbidden();
    $person->refresh();
    expect($person->email)->toBe('invited@example.test')->and($person->first_name)->not->toBe('A');
    expect(AuditEntry::where('action', 'email_change')->count())->toBe(0);
    Mail::assertNothingSent();

    // Other details still save when the email is unchanged.
    $this->patch("/contacts/{$person->id}/edit", ['email' => 'invited@example.test'] + $form)->assertSessionHasNoErrors();
    expect($person->fresh()->first_name)->toBe('A');

    // A system admin may move it.
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    $this->patch("/contacts/{$person->id}/edit", $form)->assertSessionHasNoErrors();
    expect($person->fresh()->email)->toBe('someone-else@example.test');
    Mail::assertSent(LoginEmailChanged::class, 1);
})->with(['system_admin', 'user']);

it('does not let a demoted officer log-in be taken over by changing the contact email', function () {
    Mail::fake();
    contactStaff();
    $login = Contact::factory()->systemAdmin()->create(['email' => 'treasurer@example.test', 'password_set_at' => now()]);

    // The log-in drops to a user (by a system admin); the address still is not the editor's to move.
    $login->login = LoginKind::User;
    $login->save();

    $this->patch("/contacts/{$login->id}/edit", ['first_name' => 'A', 'last_name' => 'B', 'email' => 'attacker@example.test'])
        ->assertSessionHasErrors('email');
    expect($login->fresh()->email)->toBe('treasurer@example.test');
    Mail::assertNothingSent();
});

it('lets the bulk add give a log-in to someone whose email their organisation shares', function () {
    Mail::fake();
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    Contact::factory()->organisation('Made-up Trust')->create(['first_name' => 'Jane', 'last_name' => 'Smith', 'email' => 'jane@example.test']);
    StarterGroups::ensure('residents');

    $this->post('/contacts/add-many', ['batch' => 'Jane, Smith, jane@example.test, residents'])->assertSessionHasNoErrors();

    expect(Contact::where('email', 'jane@example.test')->count())->toBe(2)
        ->and(Contact::where('login_email', 'jane@example.test')->sole()->isOrganisation())->toBeFalse();
    Mail::assertSent(Invitation::class, 1);
});

it('never lets staff withdraw their own contact, and hides the control on their own page', function () {
    $user = contactStaff('finance-team');

    $this->get("/contacts/{$user->id}")->assertOk()->assertDontSee('Withdraw this contact');
    $this->patch("/contacts/{$user->id}/withdraw", ['reason' => 'Typed twice'])->assertForbidden();

    $user->refresh();
    expect($user->withdrawn_at)->toBeNull()->and($user->login)->toBe(LoginKind::User);

    // Someone else's page still has it.
    $other = Contact::factory()->withoutLogin()->create();
    $this->get("/contacts/{$other->id}")->assertOk()->assertSee('Withdraw this contact');
});

it('refuses to make a contact with carer links or a stay an organisation', function () {
    contactStaff();
    $child = Contact::factory()->withoutLogin()->create(['first_name' => 'Kid', 'last_name' => 'Madeup']);
    $carer = Contact::factory()->withoutLogin()->create(['first_name' => 'Carer', 'last_name' => 'Madeup']);
    CarerLink::factory()->create(['contact_id' => $child->id, 'carer_contact_id' => $carer->id, 'from' => '2020-01-01']);
    $tenant = Contact::factory()->withoutLogin()->create(['first_name' => 'Tenant', 'last_name' => 'Madeup']);
    Occupancy::factory()->create(['contact_id' => $tenant->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);

    foreach ([$child, $carer] as $contact) {
        $this->patch("/contacts/{$contact->id}/edit", ['organisation_name' => 'Made-up Trust', 'first_name' => $contact->first_name, 'last_name' => 'Madeup'])
            ->assertSessionHasErrors(['organisation_name' => 'This contact has a carer or looks after someone, so it cannot be an organisation: end those links first, or add the organisation as a contact of its own.']);
    }
    $this->patch("/contacts/{$tenant->id}/edit", ['organisation_name' => 'Made-up Trust', 'first_name' => 'Tenant', 'last_name' => 'Madeup'])
        ->assertSessionHasErrors(['organisation_name' => 'This contact lives on a lot, so it cannot be an organisation: move them out first, or add the organisation as a contact of its own.']);

    foreach ([$child, $carer, $tenant] as $contact) {
        expect($contact->fresh()->organisation_name)->toBeNull();
    }

    // Once the stay is over, the contact may become one.
    $moved = Contact::factory()->withoutLogin()->create();
    Occupancy::factory()->create(['contact_id' => $moved->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => '2021-01-01']);
    $this->patch("/contacts/{$moved->id}/edit", ['organisation_name' => 'Made-up Trust', 'first_name' => 'Jo', 'last_name' => 'Madeup'])->assertSessionHasNoErrors();
});

it('lists people as last name, first name, with organisations sorted by their own name', function () {
    contactStaff('bookkeepers');
    Contact::factory()->create(['first_name' => 'Zoe', 'last_name' => 'Abbott']);
    Contact::factory()->create(['first_name' => 'Adam', 'last_name' => 'Young']);
    Contact::factory()->organisation('Made-up Housing Co-op')->create(['first_name' => 'Jane', 'last_name' => 'Aaron']);

    $this->get('/contacts')->assertOk()
        ->assertSeeInOrder(['Abbott, Zoe', 'Made-up Housing Co-op (Jane Aaron)', 'Young, Adam']);
    $this->get('/contacts?q=Abbott, Z')->assertOk()->assertSee('Abbott, Zoe')->assertDontSee('Young, Adam');
});

it('saves and shows an address for service', function () {
    contactStaff();

    $this->post('/contacts', [
        'first_name' => 'Made-up', 'last_name' => 'Servicable', 'address_for_service' => 'PO Box 12, Bellingen NSW 2454',
    ])->assertSessionHasNoErrors();

    $person = Contact::where('last_name', 'Servicable')->sole();
    expect($person->address_for_service)->toBe('PO Box 12, Bellingen NSW 2454');
    $this->get("/contacts/{$person->id}")->assertOk()->assertSee('Address for service')->assertSee('PO Box 12, Bellingen NSW 2454');
    $this->get("/contacts/{$person->id}/edit")->assertOk()->assertSee('Address for service (optional)');

    $this->patch("/contacts/{$person->id}/edit", ['first_name' => 'Made-up', 'last_name' => 'Servicable', 'address_for_service' => 'PO Box 99, Bellingen NSW 2454'])
        ->assertSessionHasNoErrors();
    $entry = AuditEntry::where('subject_type', Contact::class)->where('subject_id', $person->id)->where('action', 'update')->latest('id')->firstOrFail();
    expect($entry->summary)->not->toContain('PO Box');
    expect(DB::table('audit_personal')->where('audit_entry_id', $entry->id)->where('slot', 'like', '%address_for_service')->count())->toBeGreaterThan(0);
});

it('falls back to the postal address for service', function () {
    $own = Contact::factory()->create(['address' => 'X', 'address_for_service' => 'Y']);
    $postal = Contact::factory()->create(['address' => 'X', 'address_for_service' => null]);
    $none = Contact::factory()->create(['address' => null, 'address_for_service' => null]);

    expect($own->serviceAddress())->toBe('Y')->and($own->hasOwnServiceAddress())->toBeTrue()
        ->and($postal->serviceAddress())->toBe('X')->and($postal->hasOwnServiceAddress())->toBeFalse()
        ->and($none->serviceAddress())->toBeNull()->and($none->hasOwnServiceAddress())->toBeFalse();
});

it('shows every detail on the contact page, saying none where a detail is empty', function () {
    contactStaff();
    $person = Contact::factory()->withoutLogin()->create([
        'first_name' => 'Minerva', 'last_name' => 'Madeup', 'email' => 'minerva@example.test',
        'phone' => '0400 000 023', 'mobile' => null, 'address' => '12 Pretend St, Nowhere',
        'address_for_service' => null, 'notes' => 'Prefers email',
    ]);

    $this->get("/contacts/{$person->id}")->assertOk()
        ->assertSeeInOrder(['First name', 'Minerva', 'Last name', 'Madeup', 'Email', 'minerva@example.test',
            'Phone', '0400 000 023', 'Mobile', 'none', 'Postal address', '12 Pretend St, Nowhere',
            'Address for service', 'none, the postal address is used', 'Notes for staff', 'Prefers email']);
});

it('shows an organisation name in the details, and no staff notes to the person themselves', function () {
    $org = Contact::factory()->organisation('Made-up Land Trust')->create(['first_name' => 'Jane', 'last_name' => 'Madeup', 'notes' => 'Secret staff note']);
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create(['last_name' => 'Staffington-Quill']));
    $this->get("/contacts/{$org->id}")->assertOk()->assertSeeInOrder(['Organisation name', 'Made-up Land Trust', 'First name', 'Jane']);

    $self = Contact::factory()->inGroup('residents')->create(['notes' => 'Secret staff note']);
    $this->actingAs($self)->get("/contacts/{$self->id}")->assertOk()->assertSee('Postal address')->assertDontSee('Notes for staff')->assertDontSee('Secret staff note');
});

it('says where at Bend someone lives when they have no postal address', function () {
    contactStaff();
    $lot = Lot::factory()->create(['lot_no' => '1']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'House 1']);
    $resident = Contact::factory()->withoutLogin()->create(['address' => null, 'address_for_service' => null]);
    Occupancy::factory()->create(['contact_id' => $resident->id, 'household_id' => $household->id, 'role' => 'family', 'moved_in' => '2020-02-01']);
    $visitor = Contact::factory()->withoutLogin()->create(['address' => null]);
    Occupancy::factory()->create(['contact_id' => $visitor->id, 'household_id' => $household->id, 'role' => 'visitor', 'moved_in' => '2020-02-01']);

    $this->get("/contacts/{$resident->id}")->assertOk()
        ->assertSeeInOrder(['Postal address', 'none, lives at Lot 1, House 1 at Bend', 'Address for service', 'none']);
    $this->get("/contacts/{$visitor->id}")->assertOk()->assertDontSee('lives at Lot 1');
});

it('shows an organisation only the cards that fit an organisation', function () {
    $this->actingAs(Contact::factory()->systemAdmin()->inGroup('admin-team')->create());
    $agency = Contact::factory()->organisation('Made-up Realty')->create();
    $person = Contact::factory()->create();

    $this->get("/contacts/{$agency->id}")->assertOk()->assertSee('id="details"', false)
        ->assertDontSee('id="login"', false)->assertDontSee('id="homes"', false)->assertDontSee('id="groups"', false)
        ->assertDontSee('id="carers"', false)->assertDontSeeText("Remove this person's data");
    $this->get("/contacts/{$person->id}")->assertOk()
        ->assertSee('id="login"', false)->assertSee('id="homes"', false)->assertSee('id="groups"', false)->assertSee('id="carers"', false);
});

it('keeps organisations out of groups', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $agency = Contact::factory()->organisation('Made-up Realty')->create(['first_name' => 'Jo', 'last_name' => 'Example']);
    $group = Group::factory()->create();

    $this->get("/contacts/{$agency->id}/edit")->assertOk()->assertDontSee('name="groups[]"', false);
    $this->patch("/contacts/{$agency->id}/edit", [
        'organisation_name' => 'Made-up Realty', 'first_name' => 'Jo', 'last_name' => 'Example', 'groups' => [$group->id],
    ])->assertSessionHasErrors(['groups' => 'An organisation cannot join a group.']);
    expect($agency->memberships()->count())->toBe(0);
});

it('puts the lock after the name of each contact who uses two-step log-in, in the list and the search', function () {
    contactStaff();
    $on = Contact::factory()->create(['last_name' => 'Lockwood-Uses']);
    TwoStepLogin::forceCreate(['contact_id' => $on->id, 'secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'confirmed_at' => now()]);
    $reset = Contact::factory()->create(['last_name' => 'Lockwood-Reset']);
    TwoStepLogin::forceCreate(['contact_id' => $reset->id, 'secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'confirmed_at' => now()])->withdrawWithCodes('Lost phone');
    $off = Contact::factory()->create(['last_name' => 'Lockwood-Without']);

    $row = function (string $html, Contact $c): string {
        $start = strpos($html, 'href="/contacts/'.$c->id.'"');
        expect($start)->not->toBeFalse();

        return substr($html, $start, strpos($html, '</td>', $start) - $start);
    };

    foreach ([$this->get('/contacts')->assertOk()->getContent(), $this->get('/contacts/search?q=Lockwood')->assertOk()->getContent()] as $html) {
        expect($row($html, $on))->toContain('Uses two-step log-in')
            ->and($row($html, $reset))->not->toContain('Uses two-step log-in')
            ->and($row($html, $off))->not->toContain('Uses two-step log-in');
    }
});

it('gives the log-in panel forms a plain POST fallback with the token, which works without htmx (#213)', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $target = Contact::factory()->inGroup('residents')->create();
    $this->actingAs($admin);

    $html = $this->get("/contacts/{$target->id}")->assertOk()->getContent();
    preg_match_all('/<form\b[^>]*\bhx-(post|patch)="[^"]*"[^>]*>/', $html, $forms);
    preg_match_all('/<form\b[^>]*\bhx-(post|patch)="[^"]*"[^>]*>\s*<input type="hidden" name="_token"/', $html, $withToken);
    // Make a system admin, end the log-in, switch off.
    expect(count($forms[0]))->toBe(3)->and(count($withToken[0]))->toBe(3);
    foreach ($forms[0] as $form) {
        expect($form)->toContain('method="POST"')->toContain('hx-disabled-elt="find button"')
            ->toMatch('/action="([^"]+)"[^>]*hx-(post|patch)="\1"/');
    }
    expect($html)->toContain('<input type="hidden" name="_method" value="PATCH">');

    // A plain browser sends PATCH as a POST with _method.
    $this->post("/contacts/{$target->id}/switch-off", ['_method' => 'PATCH', 'reason' => 'Made-up reason'])
        ->assertRedirect("/contacts/{$target->id}");
    expect($target->fresh()->active)->toBeFalse();
    $this->post("/contacts/{$target->id}/switch-on", ['_method' => 'PATCH'])->assertRedirect("/contacts/{$target->id}");
    expect($target->fresh()->active)->toBeTrue();
    $this->post("/contacts/{$target->id}/login", ['login' => 'system_admin'])->assertRedirect("/contacts/{$target->id}");
    expect($target->fresh()->login)->toBe(LoginKind::SystemAdmin);
});

it('shows where a person lives and the lots they own in one Lives at card (#392)', function () {
    contactStaff();
    $person = Contact::factory()->withoutLogin()->create();
    $home = Household::factory()->create(['lot_id' => Lot::factory()->create(['lot_no' => '7'])->id, 'label' => 'House 7']);
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $home->id, 'role' => 'tenant', 'moved_in' => '2024-03-01', 'moved_out' => null]);
    LotOwner::factory()->create(['contact_id' => $person->id, 'lot_id' => Lot::factory()->create(['lot_no' => '12'])->id, 'owned_from' => '2019-01-01', 'owned_to' => null]);

    $html = $this->get("/contacts/{$person->id}")->assertOk()->getContent();
    $card = Str::before(Str::after($html, 'id="homes-heading"'), '</table>');

    expect($html)->toContain('>Lives at<')
        ->not->toContain('Where they live or lived')
        ->not->toContain('>Owns<')
        ->and($card)->toContain('Lot 7, House 7')->toContain('living here')
        ->toContain('Lot 12')->toContain('Owns the lot');
});

it('keeps the contact page forms behind buttons and opens one again when a save is refused', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $person = Contact::factory()->inGroup('residents')->create();
    $page = "/contacts/{$person->id}";
    $outside = fn (string $html): string => preg_replace('#<dialog.*?</dialog>#s', '', $html);

    $html = $this->actingAs($admin)->get($page)->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="add-carer"')->toContain("data-dialog-open=\"switch-off-{$person->id}\"")->toContain('data-dialog-open="withdraw-contact"')
        ->and($outside($html))->not->toContain('name="carer_contact_id"')->not->toContain('name="reason"');
    $this->followingRedirects()->from($page)->post("/contacts/{$person->id}/carers", ['carer_contact_id' => '', 'dialog' => 'add-carer'])
        ->assertOk()->assertSee('<dialog id="add-carer" data-open-on-load', false);
    $this->followingRedirects()->from($page)->patch("/contacts/{$person->id}/withdraw", ['reason' => '', 'dialog' => 'withdraw-contact'])
        ->assertOk()->assertSee('<dialog id="withdraw-contact" data-open-on-load', false);

    $nobody = Contact::factory()->inNoGroup()->create(['login' => LoginKind::None]);
    $html = $this->get("/contacts/{$nobody->id}")->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="give-login"')->and($outside($html))->not->toContain('name="groups[]"');
});
