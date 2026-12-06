<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Logins\ChangeLoginEmail;
use Modules\Core\Mail\LoginEmailChanged;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\ChangeRequest;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Person;
use Modules\Register\Register\WhoLivesWhere;

uses(RefreshDatabase::class);

function myResident(AccessLevel $level = AccessLevel::Neighbour, array $person = [], array $login = []): array
{
    $user = Contact::factory()->level($level)->create($login);
    $me = Person::factory()->create(['user_id' => $user->id, 'email' => $user->email, 'first_name' => 'Made-up', 'last_name' => 'Neighbour'] + $person);

    return [$user, $me];
}

it('sends a first-time visitor to the welcome, once', function () {
    [$user, $me] = myResident();

    $this->actingAs($user)->get('/')->assertRedirect('/me');
    $this->get('/me')->assertOk()->assertSee('Welcome to the new BMS!');
    $this->get('/register')->assertRedirect('/me');

    $this->post('/me/confirm', ['first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => $user->email, 'groups_sent' => 1])->assertRedirect('/');

    expect($me->fresh()->details_confirmed_at)->not->toBeNull();
    $this->get('/')->assertOk();
    $this->get('/me')->assertOk()->assertDontSee('Welcome to the new BMS!')->assertSee('My details');
});

it('lets people without a person, auditors, and people looked after pass the welcome', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Neighbour)->create())->get('/')->assertOk();

    $auditor = Contact::factory()->level(AccessLevel::Auditor)->create();
    Person::factory()->create(['user_id' => $auditor->id]);
    $this->actingAs($auditor)->get('/')->assertOk();

    $carer = Person::factory()->create();
    $child = Contact::factory()->level(AccessLevel::Neighbour)->create();
    Person::factory()->create(['user_id' => $child->id, 'carer_person_id' => $carer->id]);
    $this->actingAs($child)->get('/')->assertOk();
});

it('lets a user log out before confirming', function () {
    [$user] = myResident();

    $this->actingAs($user)->post('/logout')->assertRedirect();
});

it('saves a changed phone with an audit entry and confirms on the welcome', function () {
    [$user, $me] = myResident(person: ['phone' => '0400 000 000']);

    $this->actingAs($user)->post('/me/confirm', ['first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => $user->email, 'phone' => '0400 111 222', 'groups_sent' => 1])
        ->assertSessionHasNoErrors();

    expect($me->fresh()->phone)->toBe('0400 111 222');
    $entry = AuditEntry::where('action', 'update')->where('subject_type', Person::class)->latest('id')->first();
    expect($entry)->not->toBeNull();
});

it('edits own details any time, and keeps the birth date out of the audit entry', function () {
    [$user, $me] = myResident(person: ['details_confirmed_at' => now(), 'phone' => '0400 000 000']);

    $this->actingAs($user)->patch('/me', [
        'first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => $user->email,
        'phone' => '0400 333 444', 'postal_address' => '1 Example Street', 'birth_date' => '1980-05-06', 'groups_sent' => 1,
    ])->assertRedirect('/me');

    $me->refresh();
    expect($me->phone)->toBe('0400 333 444')->and($me->postal_address)->toBe('1 Example Street')->and($me->birth_date->toDateString())->toBe('1980-05-06');
    $json = json_encode(AuditEntry::where('subject_type', Person::class)->get()->map->only(['before_values', 'after_values'])->all());
    expect($json)->toContain('0400 333 444')->not->toContain('1980-05-06');
});

it('ticks and unticks groups, withdrawing a left membership', function () {
    [$user, $me] = myResident(person: ['details_confirmed_at' => now()]);
    $keep = Group::factory()->create(['name' => 'Gardens']);
    $leave = Group::factory()->create(['name' => 'Compost']);
    $join = Group::factory()->create(['name' => 'Bees']);
    $kept = GroupMembership::create(['person_id' => $me->id, 'group_id' => $keep->id]);
    $left = GroupMembership::create(['person_id' => $me->id, 'group_id' => $leave->id]);
    $base = ['first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => $user->email, 'groups_sent' => 1];

    $this->actingAs($user)->get('/me')->assertSee('Gardens')->assertSee('Compost')->assertSee('Bees');
    $this->patch('/me', $base + ['groups' => [$keep->id, $join->id]])->assertSessionHasNoErrors();

    expect($left->fresh()->withdrawn_at)->not->toBeNull()->and($left->fresh()->withdrawal_reason)->toBe('Left the group')
        ->and($kept->fresh()->withdrawn_at)->toBeNull()
        ->and(GroupMembership::where('person_id', $me->id)->current()->where('group_id', $join->id)->exists())->toBeTrue();

    // All unticked: the form says it sent groups, so every membership ends.
    $this->patch('/me', $base)->assertSessionHasNoErrors();
    expect(GroupMembership::where('person_id', $me->id)->current()->count())->toBe(0);
});

it('refuses an email another log-in uses, saving nothing (Review Focus 5)', function () {
    Mail::fake();
    Contact::factory()->create(['email' => 'used@example.test']);
    [$user, $me] = myResident(person: ['details_confirmed_at' => now(), 'phone' => '1'], login: ['email' => 'mine@example.test']);

    $this->actingAs($user)->from('/me')->patch('/me', ['first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => 'Used@Example.test', 'phone' => '999', 'groups_sent' => 1])
        ->assertSessionHasErrors('email');

    expect($user->fresh()->email)->toBe('mine@example.test')->and($me->fresh()->email)->toBe('mine@example.test')->and($me->fresh()->phone)->toBe('1');
    Mail::assertNothingSent();
});

it('changes the log-in email with the person email, for an officer too, and tells the old address', function () {
    Mail::fake();
    [$user, $me] = myResident(AccessLevel::Treasurer, ['details_confirmed_at' => now()], ['email' => 'old@example.test']);

    $this->actingAs($user)->patch('/me', ['first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => 'New@Example.test', 'groups_sent' => 1])
        ->assertSessionHasNoErrors();

    expect($user->fresh()->email)->toBe('new@example.test')->and($me->fresh()->email)->toBe('new@example.test');
    Mail::assertSent(LoginEmailChanged::class, fn ($m) => $m->hasTo('old@example.test'));
});

it('refuses a blank email while there is a log-in', function () {
    [$user] = myResident(person: ['details_confirmed_at' => now()]);

    $this->actingAs($user)->patch('/me', ['first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => '', 'groups_sent' => 1])
        ->assertSessionHasErrors('email');
    expect($user->fresh()->email)->not->toBe('');
});

it('sends the old-address notice only after the change commits', function () {
    Mail::fake();
    $user = Contact::factory()->create(['email' => 'old@example.test']);
    $actor = Contact::factory()->create();

    try {
        DB::transaction(function () use ($user, $actor) {
            app(ChangeLoginEmail::class)($user, 'new@example.test', $actor);
            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    Mail::assertNothingSent();
    expect($user->fresh()->email)->toBe('old@example.test');
});

it('sends the old-address notice when the change commits', function () {
    Mail::fake();
    $user = Contact::factory()->create(['email' => 'old@example.test']);
    $actor = Contact::factory()->create();

    DB::transaction(function () use ($user, $actor) {
        app(ChangeLoginEmail::class)($user, 'new@example.test', $actor);
        Mail::assertNothingSent();
    });

    Mail::assertSent(LoginEmailChanged::class, 1);
});

it('shows where they live and sends a correction to the Secretary instead of editing it', function () {
    [$user, $me] = myResident(person: ['details_confirmed_at' => now()]);
    $lot = Lot::factory()->create(['lot_no' => 'L9']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => '9a']);
    $occupancy = Occupancy::factory()->create(['person_id' => $me->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);

    $this->actingAs($user)->get('/me')->assertOk()->assertSee('9a')->assertSee('Tenant');

    $this->post('/me/correction', ['where_i_live' => 'I am an owner, not a tenant'])->assertRedirect('/me');

    $request = ChangeRequest::sole();
    expect($request->person_id)->toBe($me->id)->and($request->field)->toBe('where_i_live')
        ->and($request->requested_value)->toBe('I am an owner, not a tenant')->and($request->current_value)->toContain('9a')
        ->and($request->done_on)->toBeNull()
        ->and($occupancy->fresh()->role)->toBe('tenant');
    expect(AuditEntry::where('subject_type', ChangeRequest::class)->count())->toBe(1);

    $this->post('/me/correction', ['where_i_live' => ' '])->assertSessionHasErrors('where_i_live');
});

it('sends a correction from the welcome form too, and confirms', function () {
    [$user, $me] = myResident();

    $this->actingAs($user)->post('/me/confirm', ['first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => $user->email, 'groups_sent' => 1, 'where_i_live' => 'Lot 4, not lot 5'])
        ->assertRedirect('/');

    expect(ChangeRequest::sole()->requested_value)->toBe('Lot 4, not lot 5')->and($me->fresh()->details_confirmed_at)->not->toBeNull();
});

it('lets a carer open and save the details of someone they look after, and no one else', function () {
    [$user, $me] = myResident(person: ['details_confirmed_at' => now()]);
    $child = Person::factory()->create(['carer_person_id' => $me->id, 'first_name' => 'Little', 'last_name' => 'One']);
    $stranger = Person::factory()->create(['first_name' => 'Not', 'last_name' => 'Mine']);

    $this->actingAs($user)->get("/me?person={$child->id}")->assertOk()->assertSee('Little');
    $this->patch("/me?person={$child->id}", ['first_name' => 'Little', 'last_name' => 'One', 'phone' => '0400 555 666', 'groups_sent' => 1])->assertSessionHasNoErrors();
    expect($child->fresh()->phone)->toBe('0400 555 666');

    $this->get("/me?person={$stranger->id}")->assertForbidden();
    $this->patch("/me?person={$stranger->id}", ['first_name' => 'X', 'last_name' => 'Y', 'groups_sent' => 1])->assertForbidden();
    expect($stranger->fresh()->first_name)->toBe('Not');
});

it('shows no My details to a log-in with no person', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Neighbour)->create())->get('/me')->assertNotFound();
});

function stayHousehold(string $lotNo = 'L7', string $label = '7a'): Household
{
    return Household::factory()->create(['lot_id' => Lot::factory()->create(['lot_no' => $lotNo])->id, 'label' => $label]);
}

function stayToday(): string
{
    return now()->timezone('Australia/Sydney')->toDateString();
}

it('records a house-sitting stay at another house, which the house-sitter can then see', function () {
    [$user, $me] = myResident(person: ['details_confirmed_at' => now()]);
    $away = stayHousehold();
    $until = now()->timezone('Australia/Sydney')->addDays(20)->toDateString();

    $this->actingAs($user)->get('/me')->assertOk()->assertSee('Staying at another house for a while?')->assertSee('Lot L7, 7a');
    $this->post('/me/stays', ['household_id' => $away->id, 'role' => 'house_sitter', 'expected_until' => $until])->assertRedirect('/me')->assertSessionHasNoErrors();

    $stay = Occupancy::sole();
    expect($stay->role)->toBe('house_sitter')->and($stay->person_id)->toBe($me->id)->and($stay->household_id)->toBe($away->id)
        ->and($stay->moved_in->toDateString())->toBe(stayToday())->and($stay->expected_until->toDateString())->toBe($until);
    expect(app(WhoLivesWhere::class)->visibleLotIds($user))->toBe([$away->lot_id]);
    $this->get('/me')->assertSee('House-sitter')->assertSee('Staying until about')->assertSee("I've left", false);
    expect(AuditEntry::where('subject_type', Occupancy::class)->where('action', 'create')->count())->toBe(1);
});

it('ends a stay with today and raises no final account', function () {
    [$user, $me] = myResident(person: ['details_confirmed_at' => now()]);
    $away = stayHousehold();
    $stay = Occupancy::factory()->create(['person_id' => $me->id, 'household_id' => $away->id, 'role' => 'house_sitter', 'moved_in' => '2026-11-01', 'expected_until' => '2027-01-31']);

    $this->actingAs($user)->post("/me/stays/{$stay->id}/leave")->assertRedirect('/me');

    expect($stay->fresh()->moved_out->toDateString())->toBe(stayToday())
        ->and(FinalAccount::count())->toBe(0)
        ->and(app(WhoLivesWhere::class)->visibleLotIds($user))->toBe([]);
    $this->get('/me')->assertDontSee("I've left", false);
});

it('refuses a stay as owner or tenant, at your own house, or ending before it starts (422)', function () {
    [$user, $me] = myResident(person: ['details_confirmed_at' => now()]);
    $away = stayHousehold();
    $own = stayHousehold('L8', '8a');
    Occupancy::factory()->create(['person_id' => $me->id, 'household_id' => $own->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    $this->actingAs($user);

    foreach (['owner', 'tenant', 'family'] as $role) {
        $this->postJson('/me/stays', ['household_id' => $away->id, 'role' => $role, 'expected_until' => '2099-01-01'])->assertUnprocessable()->assertJsonValidationErrors('role');
    }
    $this->postJson('/me/stays', ['household_id' => $own->id, 'role' => 'visitor', 'expected_until' => '2099-01-01'])->assertUnprocessable()->assertJsonValidationErrors('household_id');
    $this->postJson('/me/stays', ['household_id' => $away->id, 'role' => 'visitor', 'expected_until' => '2020-01-01'])->assertUnprocessable()->assertJsonValidationErrors('expected_until');
    expect(Occupancy::count())->toBe(1);
});

it("refuses ending someone else's stay or a home that is not a stay", function () {
    [$user, $me] = myResident(person: ['details_confirmed_at' => now()]);
    $other = Person::factory()->create();
    $theirs = Occupancy::factory()->create(['person_id' => $other->id, 'household_id' => stayHousehold()->id, 'role' => 'visitor']);
    $home = Occupancy::factory()->create(['person_id' => $me->id, 'household_id' => stayHousehold('L8', '8a')->id, 'role' => 'tenant']);

    $this->actingAs($user)->post("/me/stays/{$theirs->id}/leave")->assertForbidden();
    $this->post("/me/stays/{$home->id}/leave")->assertForbidden();
    expect($theirs->fresh()->moved_out)->toBeNull()->and($home->fresh()->moved_out)->toBeNull();
});

it('shows and compares the log-in email when the person email differs', function () {
    Mail::fake();
    [$user, $me] = myResident(person: ['details_confirmed_at' => now(), 'email' => 'person@example.test'], login: ['email' => 'login@example.test']);

    $this->actingAs($user)->get('/me')->assertSee('value="login@example.test"', false)->assertDontSee('person@example.test');
    $this->patch('/me', ['first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => 'login@example.test', 'groups_sent' => 1])->assertSessionHasNoErrors();

    expect($user->fresh()->email)->toBe('login@example.test')->and($me->fresh()->email)->toBe('login@example.test');
    Mail::assertNothingSent();
});

it('says so when the roles owing work hours are not set, and never guesses', function () {
    [$user, $me] = myResident(person: ['details_confirmed_at' => now()]);
    Occupancy::factory()->create(['person_id' => $me->id, 'household_id' => stayHousehold()->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);

    $this->actingAs($user)->get('/me')->assertOk()->assertSee('Work-hours roles are not set yet; ask the treasurer.')->assertDontSee('responsible for work hours');
});

it('answers an htmx request from someone who must welcome with HX-Redirect, not a page', function () {
    [$user] = myResident();

    $this->actingAs($user)->get('/register/search', ['HX-Request' => 'true'])->assertNoContent()->assertHeader('HX-Redirect', '/me');
});

it('sends a neighbour with no person from /register to the home page', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Neighbour)->create())->get('/register')->assertRedirect('/');
});

it('shows Where I live to a neighbour, linked to the one lot or to /register, and hides it with none', function () {
    [$user, $me] = myResident(person: ['details_confirmed_at' => now()]);
    $this->actingAs($user)->get('/')->assertDontSee('Where I live');

    $first = stayHousehold();
    Occupancy::factory()->create(['person_id' => $me->id, 'household_id' => $first->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    $this->get('/')->assertSee('Where I live')->assertSee("href=\"/register/lots/{$first->lot_id}\"", false);

    Occupancy::factory()->create(['person_id' => $me->id, 'household_id' => stayHousehold('L8', '8a')->id, 'role' => 'visitor', 'moved_in' => '2020-01-01']);
    $this->get('/')->assertSee('href="/register"', false)->assertSee('Where I live');
});

it('refuses a stay without until-about, and offers no leaving for an other-role home with no expected end', function () {
    [$user, $me] = myResident(person: ['details_confirmed_at' => now()]);
    $away = stayHousehold();
    $home = Occupancy::factory()->create(['person_id' => $me->id, 'household_id' => stayHousehold('L8', '8a')->id, 'role' => 'other', 'moved_in' => '2020-01-01']);

    $this->actingAs($user)->postJson('/me/stays', ['household_id' => $away->id, 'role' => 'visitor'])->assertUnprocessable()->assertJsonValidationErrors('expected_until');
    $this->get('/me')->assertDontSee("I've left", false);
    $this->post("/me/stays/{$home->id}/leave")->assertForbidden();
    expect($home->fresh()->moved_out)->toBeNull();
});

it('ends an "other" stay with no final account, as moving out does (ruling K)', function () {
    [$user, $me] = myResident(person: ['details_confirmed_at' => now()]);
    $stay = Occupancy::factory()->create(['person_id' => $me->id, 'household_id' => stayHousehold()->id, 'role' => 'other', 'moved_in' => '2026-11-01', 'expected_until' => '2027-01-31']);

    $this->actingAs($user)->post("/me/stays/{$stay->id}/leave")->assertRedirect('/me');

    expect($stay->fresh()->moved_out->toDateString())->toBe(stayToday())
        ->and(FinalAccount::count())->toBe(0);
});
