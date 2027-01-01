<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Logins\ChangeLoginEmail;
use Modules\Core\Mail\ConfirmLoginEmail;
use Modules\Core\Mail\LoginEmailChanged;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Occupancy\WhoLivesWhere;
use Tests\Support\PolicyFixture;

function mdMyResident(string $level = 'residents', array $person = [], array $login = []): array
{
    // The log-in and the register record are one contact; the pair keeps the tests' reading.
    $user = Contact::factory()->inGroup($level)->create($person + $login + ['first_name' => 'Made-up', 'last_name' => 'Neighbour', 'details_confirmed_at' => null]);

    return [$user, $user];
}

it('sends a first-time visitor to the welcome, once', function () {
    [$user, $me] = mdMyResident();

    $this->actingAs($user)->get('/')->assertRedirect('/me');
    $this->get('/me')->assertOk()->assertSee('Welcome to the new BMS!');
    $this->get('/register')->assertRedirect('/me');

    $this->post('/me/confirm', ['first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => $user->email])->assertRedirect('/');

    expect($me->fresh()->details_confirmed_at)->not->toBeNull();
    $this->get('/')->assertOk();
    $this->get('/me')->assertOk()->assertDontSee('Welcome to the new BMS!')->assertSee('My details');
});

it('lets auditors and people looked after pass the welcome', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create(['details_confirmed_at' => null]);
    $this->actingAs($auditor)->get('/')->assertOk();

    $carer = Contact::factory()->create();
    $child = Contact::factory()->inGroup('residents')->caredForBy($carer)->create(['details_confirmed_at' => null]);
    $this->actingAs($child)->get('/')->assertOk();
});

it('lets a user log out before confirming', function () {
    [$user] = mdMyResident();

    $this->actingAs($user)->post('/logout')->assertRedirect();
});

it('saves a changed phone with an audit entry and confirms on the welcome', function () {
    [$user, $me] = mdMyResident(person: ['phone' => '0400 000 000']);

    $this->actingAs($user)->post('/me/confirm', ['first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => $user->email, 'phone' => '0400 111 222'])
        ->assertSessionHasNoErrors();

    expect($me->fresh()->phone)->toBe('0400 111 222');
    $entry = AuditEntry::where('action', 'update')->where('subject_type', Contact::class)->latest('id')->first();
    expect($entry)->not->toBeNull();
});

it('edits own details any time', function () {
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now(), 'phone' => '0400 000 000']);

    $this->actingAs($user)->patch('/me', [
        'email' => $user->email, 'phone' => '0400 333 444', 'address' => '1 Example Street',
    ])->assertRedirect('/me');

    $me->refresh();
    expect($me->phone)->toBe('0400 333 444')->and($me->address)->toBe('1 Example Street');
});

it('joins and leaves from the groups on My details, and ignores ticks a form still sends', function () {
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now()]);
    $keep = Group::factory()->create(['name' => 'Gardens']);
    $join = Group::factory()->create(['name' => 'Bees']);
    $kept = GroupMembership::factory()->create(['contact_id' => $me->id, 'group_id' => $keep->id]);

    // Groups to join are on the groups list now (#417): My details lists only the person's own.
    $this->actingAs($user)->get('/me')->assertSee('Gardens')->assertSee('Leave')->assertDontSee('Bees')->assertDontSee('/join"', false);
    $this->post(route('groups.join', $join->id, false))->assertRedirect()->assertSessionHasNoErrors();
    $this->get('/me')->assertSee('Bees')->assertSee('Member since');

    // Saving the details changes no membership, whatever groups the form sends.
    $this->patch('/me', ['first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => $user->email, 'groups' => [Group::factory()->create(['name' => 'Chess'])->id]])->assertSessionHasNoErrors();
    expect(GroupMembership::where('contact_id', $me->id)->open()->pluck('group_id')->all())->toEqualCanonicalizing([$keep->id, $join->id]);

    $this->post(route('groups.leave', $keep->id, false))->assertRedirect()->assertSessionHasNoErrors();
    expect($kept->fresh()->until_date?->toDateString())->toBe(now()->toDateString())->and($kept->fresh()->withdrawn_at)->toBeNull();
});

it('refuses an email another log-in uses, saving nothing (Review Focus 5)', function () {
    Mail::fake();
    Contact::factory()->create(['email' => 'used@example.test']);
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now(), 'phone' => '1'], login: ['email' => 'mine@example.test']);

    $this->actingAs($user)->from('/me')->patch('/me', ['first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => 'Used@Example.test', 'phone' => '999'])
        ->assertSessionHasErrors('email');

    expect($user->fresh()->email)->toBe('mine@example.test')->and($me->fresh()->email)->toBe('mine@example.test')->and($me->fresh()->phone)->toBe('1');
    Mail::assertNothingSent();
});

it('changes the log-in email with the person email, for an officer too, and tells the old address', function () {
    Mail::fake();
    [$user, $me] = mdMyResident('finance-team', ['details_confirmed_at' => now()], ['email' => 'old@example.test']);

    $this->actingAs($user)->post('/me/email', ['email' => 'New@Example.test', 'current_password' => 'password'])->assertSessionHasNoErrors();
    Mail::assertSent(ConfirmLoginEmail::class, function ($m) {
        $this->post(parse_url($m->url, PHP_URL_PATH))->assertRedirect('/me');

        return $m->hasTo('new@example.test');
    });

    expect($user->fresh()->email)->toBe('new@example.test')->and($me->fresh()->email)->toBe('new@example.test');
    Mail::assertSent(LoginEmailChanged::class, fn ($m) => $m->hasTo('old@example.test'));
});

it('refuses a blank email while there is a log-in', function () {
    [$user] = mdMyResident(person: ['details_confirmed_at' => now()]);

    $this->actingAs($user)->patch('/me', ['first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => ''])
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

it('shows where they live, with no way to change it here', function () {
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now()]);
    $lot = Lot::factory()->create(['lot_no' => 'L9']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => '9a']);
    Occupancy::factory()->create(['contact_id' => $me->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);

    $this->actingAs($user)->get('/me')->assertOk()->assertSee('9a')->assertSee('Tenant')
        ->assertSee('ask whoever keeps the register, in person or by email')->assertDontSee('where_i_live');
});

it('lets a carer open and save the details of someone they look after, and no one else', function () {
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now()]);
    $child = Contact::factory()->caredForBy($me)->create(['first_name' => 'Little', 'last_name' => 'One']);
    $stranger = Contact::factory()->create(['first_name' => 'Not', 'last_name' => 'Mine']);

    $this->actingAs($user)->get("/me?person={$child->id}")->assertOk()->assertSee('Little');
    $this->patch("/me?person={$child->id}", ['first_name' => 'Little', 'last_name' => 'One', 'phone' => '0400 555 666'])->assertSessionHasNoErrors();
    expect($child->fresh()->phone)->toBe('0400 555 666');

    $this->get("/me?person={$stranger->id}")->assertForbidden();
    $this->patch("/me?person={$stranger->id}", ['first_name' => 'X', 'last_name' => 'Y'])->assertForbidden();
    expect($stranger->fresh()->first_name)->toBe('Not');
});

function mdStayHousehold(string $lotNo = 'L7', string $label = '7a'): Household
{
    return Household::factory()->create(['lot_id' => Lot::factory()->create(['lot_no' => $lotNo])->id, 'label' => $label]);
}

function mdStayToday(): string
{
    return now()->timezone('Australia/Sydney')->toDateString();
}

// A stay recorded here is the person's word alone, so it no longer opens the lot page (#180): the
// house-sitter does not see the lot until the owner or the Admin Team records the stay.
it('records a house-sitting stay at another house, which does not open that lot', function () {
    PolicyFixture::set('bms-application', ['register.stay_max_months' => '6', 'register.declared_stays_count' => 'at_once'], '2016-07-01');
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now()]);
    $away = mdStayHousehold();
    $until = now()->timezone('Australia/Sydney')->addDays(20)->toDateString();

    $this->actingAs($user)->get('/me')->assertOk()->assertSee('Staying at another house for a while?')->assertSee('Lot L7, 7a');
    $this->post('/me/stays', ['household_id' => $away->id, 'role' => 'house_sitter', 'expected_until' => $until])->assertRedirect('/me')->assertSessionHasNoErrors();

    $stay = Occupancy::sole();
    expect($stay->role)->toBe('house_sitter')->and($stay->contact_id)->toBe($me->id)->and($stay->household_id)->toBe($away->id)
        ->and($stay->moved_in->toDateString())->toBe(mdStayToday())->and($stay->expected_until->toDateString())->toBe($until);
    expect($stay->self_declared)->toBeTrue()->and(app(WhoLivesWhere::class)->visibleLotIds($user))->toBe([]);
    $this->followingRedirects()->get("/register/lots/{$away->lot_id}")->assertForbidden();
    $this->get('/me')->assertSee('House-sitter')->assertSee('Staying until about')->assertSee("I've left", false);
    expect(AuditEntry::where('subject_type', Occupancy::class)->where('action', 'create')->count())->toBe(1);
});

it('ends a stay with today and raises no final account', function () {
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now()]);
    $away = mdStayHousehold();
    $stay = Occupancy::factory()->create(['contact_id' => $me->id, 'household_id' => $away->id, 'role' => 'house_sitter', 'moved_in' => '2026-11-01', 'expected_until' => '2027-01-31']);

    $this->actingAs($user)->post("/me/stays/{$stay->id}/leave")->assertRedirect('/me');

    expect($stay->fresh()->moved_out->toDateString())->toBe(mdStayToday())
        ->and(FinalAccount::count())->toBe(0)
        ->and(app(WhoLivesWhere::class)->visibleLotIds($user))->toBe([]);
    $this->get('/me')->assertDontSee("I've left", false);
});

it('refuses a stay as owner or tenant, at your own house, or ending before it starts (422)', function () {
    PolicyFixture::set('bms-application', ['register.stay_max_months' => '6', 'register.declared_stays_count' => 'at_once'], '2016-07-01');
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now()]);
    $away = mdStayHousehold();
    $own = mdStayHousehold('L8', '8a');
    Occupancy::factory()->create(['contact_id' => $me->id, 'household_id' => $own->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    $this->actingAs($user);

    foreach (['owner', 'tenant', 'family'] as $role) {
        $this->postJson('/me/stays', ['household_id' => $away->id, 'role' => $role, 'expected_until' => '2099-01-01'])->assertUnprocessable()->assertJsonValidationErrors('role');
    }
    $soon = now()->timezone('Australia/Sydney')->addDays(20)->toDateString();
    $this->postJson('/me/stays', ['household_id' => $own->id, 'role' => 'visitor', 'expected_until' => $soon])->assertUnprocessable()->assertJsonValidationErrors('household_id');
    $this->postJson('/me/stays', ['household_id' => $away->id, 'role' => 'visitor', 'expected_until' => '2020-01-01'])->assertUnprocessable()->assertJsonValidationErrors('expected_until');
    expect(Occupancy::count())->toBe(1);
});

it("refuses ending someone else's stay or a home that is not a stay", function () {
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now()]);
    $other = Contact::factory()->create();
    $theirs = Occupancy::factory()->create(['contact_id' => $other->id, 'household_id' => mdStayHousehold()->id, 'role' => 'visitor']);
    $home = Occupancy::factory()->create(['contact_id' => $me->id, 'household_id' => mdStayHousehold('L8', '8a')->id, 'role' => 'tenant']);

    $this->actingAs($user)->post("/me/stays/{$theirs->id}/leave")->assertForbidden();
    $this->post("/me/stays/{$home->id}/leave")->assertForbidden();
    expect($theirs->fresh()->moved_out)->toBeNull()->and($home->fresh()->moved_out)->toBeNull();
});

it('says so when the roles owing work hours are not set, and never guesses', function () {
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now()]);
    Occupancy::factory()->create(['contact_id' => $me->id, 'household_id' => mdStayHousehold()->id, 'role' => 'house_sitter', 'moved_in' => '2020-01-01', 'expected_until' => '2099-01-31', 'self_declared' => true]);

    $this->actingAs($user)->get('/me')->assertOk()->assertSee('Work-hours roles are not set yet; ask whoever looks after the policies.')->assertDontSee('responsible for work hours');
});

it('answers an htmx request from someone who must welcome with HX-Redirect, not a page', function () {
    [$user] = mdMyResident();

    $this->actingAs($user)->get('/register/search', ['HX-Request' => 'true'])->assertNoContent()->assertHeader('HX-Redirect', '/me');
});

it('shows every lot one lives on or owns on My details, the lived-on one first, with no menu entry of its own (#474)', function () {
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now()]);
    $this->actingAs($user)->get('/me')->assertOk()->assertDontSee('You live here')->assertDontSee('You own this lot');

    $owned = [mdStayHousehold('L3', '3a'), mdStayHousehold('L12', '12a')];
    foreach ($owned as $household) {
        LotOwner::factory()->create(['contact_id' => $me->id, 'lot_id' => $household->lot_id, 'owned_from' => '2020-01-01']);
    }
    $home = mdStayHousehold('L8', '8a');
    Occupancy::factory()->create(['contact_id' => $me->id, 'household_id' => $home->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    $other = mdStayHousehold('L9', '9a');

    $this->get('/me')->assertOk()->assertDontSee('Where I live')
        ->assertSeeInOrder(['id="lot-'.$home->lot_id.'"', 'You live here.', 'Household 8a', 'id="lot-'.$owned[0]->lot_id.'"', 'You own this lot.', 'Household 3a', 'id="lot-'.$owned[1]->lot_id.'"', 'You own this lot.', 'Household 12a'], false)
        ->assertDontSee('id="lot-'.$other->lot_id.'"', false);
    // The lot page's address leads there and takes the message of a save along; another's lot stays closed.
    $this->withSession(['status' => 'Made-up message'])->followingRedirects()->get("/register/lots/{$owned[0]->lot_id}")->assertOk()->assertSee('Made-up message')->assertSee('You own this lot.');
    $this->followingRedirects()->get("/register/lots/{$other->lot_id}")->assertForbidden();
    $this->get('/register')->assertRedirect('/me');
});

it('says so when one lives on a lot of one\'s own (#474)', function () {
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now()]);
    $home = mdStayHousehold('L8', '8a');
    Occupancy::factory()->create(['contact_id' => $me->id, 'household_id' => $home->id, 'role' => 'owner', 'moved_in' => '2020-01-01']);
    LotOwner::factory()->create(['contact_id' => $me->id, 'lot_id' => $home->lot_id, 'owned_from' => '2020-01-01']);

    $this->actingAs($user)->get('/me')->assertOk()->assertSee('You live here and own this lot.');

    // Someone who sits for a house stays there; it is not their home.
    [$sitter, $them] = mdMyResident(person: ['details_confirmed_at' => now()]);
    Occupancy::factory()->create(['contact_id' => $them->id, 'household_id' => $home->id, 'role' => 'house_sitter', 'moved_in' => '2020-01-01']);
    $this->actingAs($sitter)->get('/me')->assertOk()->assertSee('You are staying here.')->assertDontSee('You live here');
});

it('does not repeat a home whose lot has its own section, and still offers to end a stay there (#474)', function () {
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now()]);
    $this->actingAs($user)->get('/me')->assertOk()->assertSee('Where you live')->assertSee('Not linked to a house yet.');

    $home = Occupancy::factory()->create(['contact_id' => $me->id, 'household_id' => mdStayHousehold('L8', '8a')->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    $this->get('/me')->assertOk()->assertSee('You live here.')->assertDontSee('Where you live')->assertDontSee('Not linked to a house')
        ->assertSee('Record a stay')->assertSee('ask whoever keeps the register')->assertDontSee("I've left", false);

    // A stay the owner or an officer recorded opens that lot, so its section ends the stay.
    $stay = Occupancy::factory()->create(['contact_id' => $me->id, 'household_id' => mdStayHousehold('L9', '9a')->id, 'role' => 'house_sitter', 'moved_in' => '2020-01-01', 'expected_until' => '2099-01-31']);
    $this->get('/me')->assertOk()->assertDontSee('Where you live')
        ->assertSeeInOrder(['id="lot-'.$home->household->lot_id.'"', 'id="lot-'.$stay->household->lot_id.'"', 'You are staying here.', 'Staying until about', "/me/stays/{$stay->id}/leave"], false);
});

it('refuses a stay without until-about, and offers no leaving for an other-role home with no expected end', function () {
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now()]);
    $away = mdStayHousehold();
    $home = Occupancy::factory()->create(['contact_id' => $me->id, 'household_id' => mdStayHousehold('L8', '8a')->id, 'role' => 'other', 'moved_in' => '2020-01-01']);

    $this->actingAs($user)->postJson('/me/stays', ['household_id' => $away->id, 'role' => 'visitor'])->assertUnprocessable()->assertJsonValidationErrors('expected_until');
    $this->get('/me')->assertDontSee("I've left", false);
    $this->post("/me/stays/{$home->id}/leave")->assertForbidden();
    expect($home->fresh()->moved_out)->toBeNull();
});

it('ends an "other" stay with no final account, as moving out does (ruling K)', function () {
    [$user, $me] = mdMyResident(person: ['details_confirmed_at' => now()]);
    $stay = Occupancy::factory()->create(['contact_id' => $me->id, 'household_id' => mdStayHousehold()->id, 'role' => 'other', 'moved_in' => '2026-11-01', 'expected_until' => '2027-01-31']);

    $this->actingAs($user)->post("/me/stays/{$stay->id}/leave")->assertRedirect('/me');

    expect($stay->fresh()->moved_out->toDateString())->toBe(mdStayToday())
        ->and(FinalAccount::count())->toBe(0);
});

it('keeps the stay and removal forms behind buttons and opens the stay form again when a stay is refused', function () {
    PolicyFixture::set('bms-application', ['register.stay_max_months' => '6', 'register.declared_stays_count' => 'at_once'], '2016-07-01');
    [$user] = mdMyResident(person: ['details_confirmed_at' => now()]);
    $this->actingAs($user);
    $outside = fn (string $html): string => preg_replace('#<dialog.*?</dialog>#s', '', $html);

    $html = $this->get('/me')->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="record-stay"')->toContain('data-dialog-open="ask-removal"')
        ->and($outside($html))->not->toContain('name="household_id"')->not->toContain('name="expected_until"');
    $this->followingRedirects()->from('/me')->post('/me/stays', ['household_id' => '', 'dialog' => 'record-stay'])
        ->assertOk()->assertSee('<dialog id="record-stay" data-open-on-load', false);
});
