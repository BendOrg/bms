<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Signatures\PolicySignatures;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Tests\Support\WorkHoursRulesFixture;

function lotUser(string $level): Contact
{
    $user = Contact::factory()->inGroup($level)->create();
    test()->actingAs($user);

    return $user;
}

it('turns a neighbour away from a lot that is not theirs (403) and shows them their own', function () {
    $user = lotUser('residents');
    $mine = Lot::factory()->create();
    $theirs = Lot::factory()->create();
    $household = Household::factory()->create(['lot_id' => $mine->id]);
    $person = $user;
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id]);

    $this->get("/register/lots/{$mine->id}")->assertOk();
    $this->get("/register/lots/{$theirs->id}")->assertForbidden();
    $this->get("/register/lots/{$theirs->id}/edit")->assertForbidden();
    $this->get('/register/lots/create')->assertForbidden();
});

it('shows a neighbour the lot but no edit buttons', function () {
    $user = lotUser('residents');
    $lot = Lot::factory()->create();
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    $person = $user;
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id]);

    $this->get("/register/lots/{$lot->id}")->assertOk()
        ->assertDontSee('Someone is moving in')->assertDontSee('Moving out')->assertDontSee('Change the owner');
});

it('shows owners over time, with an organisation and the person we write to', function () {
    lotUser('admin-team');
    $lot = Lot::factory()->create(['lot_no' => 'L11', 'unit_entitlement' => '154.00']);
    $old = Contact::factory()->create(['first_name' => 'Old', 'last_name' => 'Owner']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $old->id, 'owned_from' => '2009-03-01', 'owned_to' => '2021-07-01']);
    $org = Contact::factory()->organisation('Made-up Housing Co')->create(['first_name' => 'Contact', 'last_name' => 'Person']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $org->id, 'owned_from' => '2021-07-01']);

    $this->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee('Lot L11')->assertSee('154.00')
        ->assertSee('Made-up Housing Co (Contact Person)')
        ->assertSee('Old Owner')->assertSee('1 Mar 2009')->assertSee('1 Jul 2021');
});

it('greys past residents and offers moving out only for current ones', function () {
    lotUser('finance-team');
    $lot = Lot::factory()->create();
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => '11']);
    $now = Contact::factory()->create(['first_name' => 'Current', 'last_name' => 'Resident']);
    $past = Contact::factory()->create(['first_name' => 'Former', 'last_name' => 'Resident']);
    $current = Occupancy::factory()->create(['contact_id' => $now->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2021-06-10']);
    $gone = Occupancy::factory()->create(['contact_id' => $past->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2015-01-01', 'moved_out' => '2020-02-02']);

    $this->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee('Current Resident')->assertSee('10 Jun 2021')->assertSee('living here')
        ->assertSee('Former Resident')->assertSee('2 Feb 2020')
        ->assertSee('Someone is moving in')
        ->assertSee("/register/occupancies/{$current->id}/move-out", false)
        ->assertDontSee("/register/occupancies/{$gone->id}/move-out", false)
        ->assertSee('data-past="true"', false);
});

it('shows a withdrawn household, owner or resident nowhere', function () {
    lotUser('finance-team');
    $lot = Lot::factory()->create();
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'Wrongly entered']);
    $household->withdraw('Entered by mistake');

    $this->get("/register/lots/{$lot->id}")->assertOk()->assertDontSee('Wrongly entered');
});

it('warns about a household with no Electricity Agreement and shows one that has it', function () {
    lotUser('admin-team');
    $lot = Lot::factory()->create();
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    $payer = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Payer']);
    Occupancy::factory()->create(['contact_id' => $payer->id, 'household_id' => $household->id, 'role' => 'tenant']);
    $version = PolicySignatures::firstElectricityVersion('2020-01-01');

    $this->get("/register/lots/{$lot->id}")->assertSeeTextInOrder(['Electricity Agreement', 'not signed', 'Made-up Payer receives the bills and has not signed']);

    PolicySignature::factory()->create(['household_id' => $household->id, 'contact_id' => $payer->id, 'policy_version_id' => $version->id, 'signed_on' => '2024-03-03']);
    $this->get("/register/lots/{$lot->id}")->assertDontSee('no Electricity Agreement signed by')
        ->assertSee('Electricity Agreement v1, signed by Made-up Payer 3 Mar 2024');
});

it('records a signature with an audit entry', function () {
    lotUser('admin-team');
    $household = Household::factory()->create();
    Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant']);
    $version = PolicySignatures::firstElectricityVersion('2020-01-01');

    $this->post("/register/households/{$household->id}/signatures", ['policy_version_id' => $version->id, 'signed_on' => '2024-03-03'])
        ->assertRedirect("/register/lots/{$household->lot_id}")->assertSessionHasNoErrors();

    $signature = PolicySignature::sole();
    expect($signature->household_id)->toBe($household->id)->and($signature->recorded_by)->not->toBeNull();
    expect(AuditEntry::where('subject_type', PolicySignature::class)->count())->toBe(1);
});

it('shows a hint instead of an empty select when there is no version to sign', function () {
    lotUser('admin-team');
    $household = Household::factory()->create();

    $this->get("/register/lots/{$household->lot_id}")->assertOk()
        ->assertSee('There is no accepted version of the Electricity Agreement to sign yet.')
        ->assertSee('href="/policies"', false)
        ->assertDontSee('name="policy_version_id"', false);

    lotUser('convenors');
    $this->get("/register/lots/{$household->lot_id}")->assertDontSee('Record a signature');
});

it('refuses a signature with no version or a bad date', function () {
    lotUser('admin-team');
    $household = Household::factory()->create();

    $this->post("/register/households/{$household->id}/signatures", ['policy_version_id' => '', 'signed_on' => 'yesterday'])
        ->assertSessionHasErrors(['policy_version_id', 'signed_on']);
    expect(PolicySignature::count())->toBe(0);
});

it('records when the info pack was given, on the household\'s agreement row', function () {
    lotUser('admin-team');
    $household = Household::factory()->create();

    $this->post("/register/households/{$household->id}/info-pack", ['info_pack_given_on' => '2024-03-03'])->assertSessionHasNoErrors();
    $this->post("/register/households/{$household->id}/info-pack", ['info_pack_given_on' => '2024-04-04'])->assertSessionHasNoErrors();

    expect(ElectricityAgreement::count())->toBe(2)
        ->and(ElectricityAgreement::pluck('version')->filter()->all())->toBe([])
        ->and(ElectricityAgreement::pluck('signed_on')->filter()->all())->toBe([]);
    $this->get("/register/lots/{$household->lot_id}")->assertSeeTextInOrder(['Info pack', 'Given 4 Apr 2024']);

    $newer = ElectricityAgreement::orderByDesc('id')->first();
    $this->post("/register/info-packs/{$newer->id}/withdraw", [])->assertSessionHasErrors('reason');
    $this->post("/register/info-packs/{$newer->id}/withdraw", ['reason' => 'Wrong date'])->assertSessionHasNoErrors();
    expect($newer->fresh()->withdrawal_reason)->toBe('Wrong date');
    $this->get("/register/lots/{$household->lot_id}")->assertSeeTextInOrder(['Info pack', 'Given 3 Mar 2024']);
    $this->post("/register/households/{$household->id}/info-pack", ['info_pack_given_on' => 'soon'])->assertSessionHasErrors('info_pack_given_on');
});

it('asks for the new owner when an owner on record is posted without one', function () {
    lotUser('admin-team');
    $lot = Lot::factory()->create();

    $this->post("/register/lots/{$lot->id}/owners", ['mode' => 'add', 'owner_kind' => 'existing', 'contact_id' => '', 'organisation_name' => '', 'first_name' => '', 'last_name' => '', 'email' => '', 'owned_from' => '2026-05-01'])
        ->assertSessionHasErrors(['contact_id' => 'Choose the new owner.']);
    expect(LotOwner::where('lot_id', $lot->id)->exists())->toBeFalse();
});

it('records an owner on record as the form sends it, with the empty new-organisation fields too', function () {
    lotUser('admin-team');
    $lot = Lot::factory()->create();
    $buyer = Contact::factory()->create();

    $form = $this->get("/register/lots/{$lot->id}/owners")->assertOk()->getContent();
    expect(substr_count($form, 'name="contact_id"'))->toBe(1)
        ->and(substr_count($form, 'name="organisation_name"'))->toBe(1)
        ->and(substr_count($form, 'name="first_name"'))->toBe(1)
        ->and(substr_count($form, 'name="last_name"'))->toBe(1)
        ->and(substr_count($form, 'name="email"'))->toBe(1);

    $this->post("/register/lots/{$lot->id}/owners", [
        'mode' => 'add', 'owner_kind' => 'existing', 'contact_id' => $buyer->id,
        'organisation_name' => '', 'first_name' => '', 'last_name' => '', 'email' => '', 'owned_from' => '2026-05-01',
    ])->assertRedirect("/register/lots/{$lot->id}")->assertSessionHasNoErrors();

    expect(LotOwner::where('lot_id', $lot->id)->sole()->contact_id)->toBe($buyer->id);
});

it('changes the owner: the old ownership ends on the new start date and both show', function () {
    lotUser('admin-team');
    $lot = Lot::factory()->create();
    $old = Contact::factory()->create(['first_name' => 'Seller', 'last_name' => 'Person']);
    $new = Contact::factory()->create(['first_name' => 'Buyer', 'last_name' => 'Person']);
    $ownership = LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $old->id, 'owned_from' => '2020-01-01']);

    $this->get("/register/lots/{$lot->id}/owners")->assertOk()->assertSee('Seller Person');
    $this->post("/register/lots/{$lot->id}/owners", ['mode' => 'replace', 'owner_kind' => 'existing', 'contact_id' => $new->id, 'owned_from' => '2026-05-01'])
        ->assertRedirect("/register/lots/{$lot->id}")->assertSessionHasNoErrors();

    expect($ownership->fresh()->owned_to->toDateString())->toBe('2026-05-01');
    $created = LotOwner::where('contact_id', $new->id)->sole();
    expect($created->owned_from->toDateString())->toBe('2026-05-01')->and($created->owned_to)->toBeNull();

    $this->get("/register/lots/{$lot->id}")->assertSee('Seller Person')->assertSee('Buyer Person')->assertSee('1 May 2026');
    expect(AuditEntry::where('action', 'update')->where('subject_type', LotOwner::class)->count())->toBe(1);
});

it('refuses a new owner dated before the current ownership began, changing nothing', function () {
    lotUser('admin-team');
    $lot = Lot::factory()->create();
    $ownership = LotOwner::factory()->create(['lot_id' => $lot->id, 'owned_from' => '2020-01-01']);
    $new = Contact::factory()->create();

    $this->from("/register/lots/{$lot->id}/owners")
        ->post("/register/lots/{$lot->id}/owners", ['mode' => 'replace', 'owner_kind' => 'existing', 'contact_id' => $new->id, 'owned_from' => '2019-12-31'])
        ->assertRedirect("/register/lots/{$lot->id}/owners")->assertSessionHasErrors('owned_from');

    expect($ownership->fresh()->owned_to)->toBeNull()->and(LotOwner::count())->toBe(1);
});

it('makes a new organisation the owner, as a contact with no log-in', function () {
    lotUser('finance-team');
    $lot = Lot::factory()->create();

    $this->post("/register/lots/{$lot->id}/owners", [
        'mode' => 'replace', 'owner_kind' => 'new_organisation', 'contact_id' => '', 'organisation_name' => 'Made-up Trust',
        'first_name' => 'Jane', 'last_name' => 'Smith', 'email' => 'trust@example.test', 'owned_from' => '2026-05-01',
    ])->assertSessionHasNoErrors();

    $org = Contact::where('organisation_name', 'Made-up Trust')->sole();
    expect($org->name)->toBe('Made-up Trust (Jane Smith)')
        ->and($org->email)->toBe('trust@example.test')
        ->and($org->login)->toBe(LoginKind::None)
        ->and($org->password)->toBeNull()
        ->and(LotOwner::sole()->contact_id)->toBe($org->id)
        ->and(AuditEntry::where('module', 'core')->where('subject_id', $org->id)->where('action', 'create')->exists())->toBeTrue();
});

it('asks for the organisation and the person we write to for a new organisation', function () {
    lotUser('admin-team');
    $lot = Lot::factory()->create();

    $this->post("/register/lots/{$lot->id}/owners", ['mode' => 'add', 'owner_kind' => 'new_organisation', 'contact_id' => '', 'owned_from' => '2026-05-01'])
        ->assertSessionHasErrors(['organisation_name', 'first_name', 'last_name']);
    expect(LotOwner::count())->toBe(0);
});

it('offers organisation contacts among the owners on record', function () {
    lotUser('admin-team');
    $lot = Lot::factory()->create();
    Contact::factory()->organisation('Made-up Housing Co')->create(['first_name' => 'Jane', 'last_name' => 'Smith']);

    $this->get("/register/lots/{$lot->id}/owners")->assertOk()->assertSee('Made-up Housing Co (Jane Smith)');
});

it('edits a lot in place and audits the before and after', function () {
    lotUser('admin-team');
    $lot = Lot::factory()->create(['unit_entitlement' => '160.00']);
    $this->travel(1)->minutes();

    $this->patch("/register/lots/{$lot->id}/edit", [
        'lot_no' => $lot->lot_no, 'unit_entitlement' => '170', 'households_count' => 1, 'notes' => '',
    ])->assertRedirect("/register/lots/{$lot->id}")->assertSessionHasNoErrors();

    $entry = AuditEntry::where('action', 'update')->where('subject_type', Lot::class)->sole();
    expect($entry->before_values)->toBe(['unit_entitlement' => '160.00'])
        ->and($entry->after_values)->toHaveKey('unit_entitlement');
    expect((float) $lot->fresh()->unit_entitlement)->toBe(170.0);
});

it('writes no audit entry when a lot is saved unchanged', function () {
    lotUser('admin-team');
    $lot = Lot::factory()->create(['unit_entitlement' => '160.00']);

    $this->patch("/register/lots/{$lot->id}/edit", [
        'lot_no' => $lot->lot_no, 'unit_entitlement' => '160', 'households_count' => 1, 'notes' => '',
    ])->assertSessionHasNoErrors();

    expect(AuditEntry::where('action', 'update')->count())->toBe(0);
});

it('adds a lot, and refuses a lot number that is already used', function () {
    lotUser('finance-team');
    Lot::factory()->create(['lot_no' => 'L01']);

    $this->get('/register/lots/create')->assertOk();
    $this->post('/register/lots/create', ['lot_no' => 'L01', 'unit_entitlement' => '100', 'households_count' => 1, 'household_label' => 'House 1'])
        ->assertSessionHasErrors('lot_no');

    $this->post('/register/lots/create', ['lot_no' => 'L02', 'unit_entitlement' => '100', 'households_count' => 1, 'household_label' => 'House 2'])
        ->assertSessionHasNoErrors();
    $lot = Lot::where('lot_no', 'L02')->sole();
    $this->get("/register/lots/{$lot->id}")->assertOk();
});

it('adds and edits a household', function () {
    lotUser('admin-team');
    $lot = Lot::factory()->create();

    $this->post("/register/lots/{$lot->id}/households", ['label' => '4a', 'pays_electricity' => '1'])
        ->assertRedirect("/register/lots/{$lot->id}")->assertSessionHasNoErrors();
    $household = Household::sole();
    expect($household->label)->toBe('4a')->and($household->pays_electricity)->toBeTrue();

    $this->get("/register/households/{$household->id}/edit")->assertOk()->assertSee('4a');
    $this->patch("/register/households/{$household->id}/edit", ['label' => '4b', 'pays_electricity' => '0'])
        ->assertRedirect("/register/lots/{$lot->id}");
    expect($household->fresh()->label)->toBe('4b');
    $entry = AuditEntry::where('action', 'update')->where('subject_type', Household::class)->sole();
    // A household's label is typed text: a slot with no owner, never hashed in clear (#166).
    expect($entry->before_values['label'])->toBe('{before.label}')
        ->and($entry->beforeShown()['label'])->toBe('4a');
});

it('offers no does-work-hours tick on a household and ignores one sent anyway', function () {
    // Hours belong to people: only a person is exempted, never a whole household (ruling of 16 Dec 2026).
    lotUser('admin-team');
    $lot = Lot::factory()->create();
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => '4a', 'does_work_hours' => true]);

    $this->get("/register/lots/{$lot->id}")->assertOk()
        ->assertDontSee('does_work_hours', false)
        ->assertDontSee('Does work hours')
        ->assertDontSee('does work hours')
        ->assertDontSee('no work hours');
    $this->get("/register/households/{$household->id}/edit")->assertOk()
        ->assertDontSee('does_work_hours', false)
        ->assertDontSee('Does work hours');

    $this->patch("/register/households/{$household->id}/edit", ['label' => '4a', 'pays_electricity' => '1', 'does_work_hours' => '0'])
        ->assertRedirect("/register/lots/{$lot->id}")->assertSessionHasNoErrors();
    $this->post("/register/lots/{$lot->id}/households", ['label' => '4b', 'pays_electricity' => '1', 'does_work_hours' => '0'])
        ->assertRedirect("/register/lots/{$lot->id}")->assertSessionHasNoErrors();

    expect($household->fresh()->does_work_hours)->toBeTrue()
        ->and(Household::current()->where('label', '4b')->sole()->does_work_hours)->toBeTrue();
});

it('keeps every write to those who edit the register', function (string $level) {
    lotUser($level);
    $lot = Lot::factory()->create();
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    $person = Contact::factory()->create();

    $this->get('/register/lots/create')->assertForbidden();
    $this->post('/register/lots/create', ['lot_no' => 'X'])->assertForbidden();
    $this->get("/register/lots/{$lot->id}/edit")->assertForbidden();
    $this->patch("/register/lots/{$lot->id}/edit", [])->assertForbidden();
    $this->post("/register/lots/{$lot->id}/households", ['label' => 'x'])->assertForbidden();
    $this->get("/register/households/{$household->id}/edit")->assertForbidden();
    $this->patch("/register/households/{$household->id}/edit", [])->assertForbidden();
    $this->get("/register/lots/{$lot->id}/owners")->assertForbidden();
    $this->post("/register/lots/{$lot->id}/owners", ['mode' => 'replace', 'owner_kind' => 'existing', 'contact_id' => $person->id, 'owned_from' => '2026-01-01'])->assertForbidden();
    $this->post("/register/households/{$household->id}/signatures", ['policy_version_id' => 1, 'signed_on' => '2026-01-01'])->assertForbidden();
    $this->post("/register/households/{$household->id}/info-pack", ['info_pack_given_on' => '2026-01-01'])->assertForbidden();

    expect(LotOwner::count())->toBe(0)->and(PolicySignature::count())->toBe(0)->and(ElectricityAgreement::count())->toBe(0);
})->with(['auditors', 'convenors', 'bookkeepers', 'residents']);

it('does not mistake /register/lots/create for a lot', function () {
    lotUser('admin-team');

    $this->get('/register/lots/create')->assertOk()->assertSee('Add a lot');
    $this->get('/register/lots/9999')->assertNotFound();
});

it('adds a co-owner, keeping the current owners, and shows both', function () {
    lotUser('admin-team');
    $lot = Lot::factory()->create();
    $first = Contact::factory()->create(['first_name' => 'First', 'last_name' => 'Owner']);
    $second = Contact::factory()->create(['first_name' => 'Second', 'last_name' => 'Owner']);
    $one = LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $first->id, 'owned_from' => '2020-01-01']);

    $this->post("/register/lots/{$lot->id}/owners", ['mode' => 'add', 'owner_kind' => 'existing', 'contact_id' => $second->id, 'owned_from' => '2026-05-01'])
        ->assertSessionHasNoErrors();

    expect($one->fresh()->owned_to)->toBeNull()
        ->and(LotOwner::where('contact_id', $second->id)->sole()->owned_to)->toBeNull();
    $this->get("/register/lots/{$lot->id}")->assertSee('First Owner')->assertSee('Second Owner');
});

it('ends one ownership and leaves the other current', function () {
    lotUser('admin-team');
    $lot = Lot::factory()->create();
    $a = LotOwner::factory()->create(['lot_id' => $lot->id, 'owned_from' => '2020-01-01']);
    $b = LotOwner::factory()->create(['lot_id' => $lot->id, 'owned_from' => '2020-01-01']);
    $today = now()->timezone('Australia/Sydney')->toDateString();

    $this->post("/register/lot-owners/{$a->id}/end", ['owned_to' => $today])
        ->assertRedirect("/register/lots/{$lot->id}")->assertSessionHasNoErrors();

    expect($a->fresh()->owned_to->toDateString())->toBe($today)->and($b->fresh()->owned_to)->toBeNull();
});

it('refuses ending an ownership before it began or after today', function (string $date) {
    lotUser('admin-team');
    $a = LotOwner::factory()->create(['owned_from' => '2020-01-01']);
    if ($date === 'tomorrow') {
        $date = now()->timezone('Australia/Sydney')->addDay()->toDateString();
    }

    $this->post("/register/lot-owners/{$a->id}/end", ['owned_to' => $date])->assertSessionHasErrors('owned_to');
    expect($a->fresh()->owned_to)->toBeNull();
})->with(['2019-12-31', 'tomorrow']);

it('refuses making someone an owner who already owns the lot', function (string $mode) {
    lotUser('admin-team');
    $lot = Lot::factory()->create();
    $person = Contact::factory()->create();
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $person->id, 'owned_from' => '2020-01-01']);

    $this->post("/register/lots/{$lot->id}/owners", ['mode' => $mode, 'owner_kind' => 'existing', 'contact_id' => $person->id, 'owned_from' => '2026-05-01'])
        ->assertSessionHasErrors('owner_kind');
    expect(LotOwner::count())->toBe(1)->and(LotOwner::sole()->owned_to)->toBeNull();
})->with(['add', 'replace']);

it('refuses the same organisation twice', function () {
    lotUser('admin-team');
    $lot = Lot::factory()->create();
    $org = Contact::factory()->organisation()->create();
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $org->id]);

    $this->post("/register/lots/{$lot->id}/owners", ['mode' => 'add', 'owner_kind' => 'existing', 'contact_id' => $org->id, 'owned_from' => '2026-05-01'])
        ->assertSessionHasErrors('owner_kind');
});

it('keeps ending an ownership to those who edit the register', function (string $level) {
    lotUser($level);
    $a = LotOwner::factory()->create(['owned_from' => '2020-01-01']);

    $this->post("/register/lot-owners/{$a->id}/end", ['owned_to' => now()->timezone('Australia/Sydney')->toDateString()])->assertForbidden();
    expect($a->fresh()->owned_to)->toBeNull();
})->with(['auditors', 'convenors', 'bookkeepers', 'residents']);

it('creates the first household with the lot, since every lot has one (#72)', function () {
    lotUser('admin-team');

    $this->get('/register/lots/create')->assertOk()->assertSee('name="household_label"', false);
    $this->post('/register/lots/create', ['lot_no' => 'L09', 'unit_entitlement' => '100', 'households_count' => 1, 'household_label' => ' House 9 '])
        ->assertSessionHasNoErrors();

    $lot = Lot::where('lot_no', 'L09')->sole();
    expect(Household::current()->where('lot_id', $lot->id)->pluck('label')->all())->toBe(['House 9']);
});

it('refuses a lot without a first household or with no registered households (#72)', function () {
    lotUser('admin-team');

    $this->post('/register/lots/create', ['lot_no' => 'L10', 'unit_entitlement' => '100', 'households_count' => 0, 'household_label' => ''])
        ->assertSessionHasErrors(['households_count', 'household_label']);

    expect(Lot::where('lot_no', 'L10')->exists())->toBeFalse();
});

function hoursScene(): array
{
    WorkHoursRulesFixture::save(['wh.hours_per_period' => '24', 'wh.roles_owing' => 'owner,tenant,family']);
    test()->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    $lot = Lot::factory()->create(['lot_no' => '19']);
    $people = [];
    $back = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'House 19 Back']);
    $front = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'House 19 Front']);
    foreach ([['Antonia', $back, 'owner'], ['Madeline', $back, 'family'], ['Orlando', $front, 'owner'], ['Maria', $front, 'family']] as [$first, $household, $role]) {
        $people[$first] = Contact::factory()->inGroup('residents')->create(['first_name' => $first, 'last_name' => 'Madeup', 'details_confirmed_at' => now()]);
        Occupancy::factory()->create(['contact_id' => $people[$first]->id, 'household_id' => $household->id, 'role' => $role, 'moved_in' => '2020-01-01', 'moved_out' => null]);
    }
    foreach (['Antonia', 'Orlando'] as $owner) {
        LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $people[$owner]->id, 'owned_from' => '2015-01-01']);
    }
    foreach ([['Antonia', 10], ['Madeline', 5], ['Orlando', 7.5]] as [$first, $hours]) {
        Entry::factory()->create([
            'worker_contact_id' => $people[$first]->id, 'credit_contact_id' => $people[$first]->id,
            'task_id' => Task::factory()->approved()->create()->id,
            'work_date' => '2027-01-12', 'hours' => $hours,
        ]);
    }

    return [$lot, $people];
}

it('shows each household its hours this period: people on their own, totals only on the other (#121)', function () {
    [$lot, $people] = hoursScene();
    test()->actingAs($people['Antonia']);

    $html = $this->get("/register/lots/{$lot->id}")->assertOk()->getContent();
    expect($html)->toContain('Jan 2027')->toContain('so far: 48 h owed, 15 h done, 33 h left');
    $back = Str::before(Str::after($html, 'Household House 19 Back'), 'Household House 19 Front');
    expect($back)->toContain('so far: 48 h owed, 15 h done, 33 h left')
        ->toContain('Antonia Madeup')->toContain('Madeline Madeup')
        ->toContain('24 h owed, 10 h done, 14 h left');
    $front = Str::after($html, 'Household House 19 Front');
    expect($front)->toContain('so far: 48 h owed, 7.5 h done, 40.5 h left')
        ->not->toContain('Maria Madeup: ')->not->toContain('Orlando Madeup: ');
    $this->get("/register/lots/{$lot->id}")->assertSee('Earlier periods on My hours')->assertSee('href="/work-hours"', false);
});

it('shows no work hours with the module off (#121)', function () {
    [$lot, $people] = hoursScene();
    test()->actingAs($people['Antonia']);
    app(ModuleRegistry::class)->switchTo('workhours', false, 'Test');
    $this->get("/register/lots/{$lot->id}")->assertOk()->assertDontSee('so far:')->assertDontSee('Earlier periods on My hours');
});

it('shows no work hours line when the hours setting is missing (#121)', function () {
    $lot = Lot::factory()->create(['lot_no' => '20']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'House 20']);
    $owner = Contact::factory()->inGroup('residents')->create();
    Occupancy::factory()->create(['contact_id' => $owner->id, 'household_id' => $household->id, 'role' => 'owner', 'moved_in' => '2020-01-01', 'moved_out' => null]);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2015-01-01']);
    // No work-contributions policy version is accepted, so every setting is missing.
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    test()->actingAs($owner);
    $this->get("/register/lots/{$lot->id}")->assertOk()->assertDontSee('so far:')->assertDontSee('Earlier periods on My hours');
});

it('shows no work hours line when the hours setting is malformed (#121)', function (string $value) {
    $lot = Lot::factory()->create(['lot_no' => '21']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'House 21']);
    $owner = Contact::factory()->inGroup('residents')->create();
    Occupancy::factory()->create(['contact_id' => $owner->id, 'household_id' => $household->id, 'role' => 'owner', 'moved_in' => '2020-01-01', 'moved_out' => null]);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2015-01-01']);
    WorkHoursRulesFixture::save(['wh.hours_per_period' => $value]);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    test()->actingAs($owner);
    $this->get("/register/lots/{$lot->id}")->assertOk()->assertDontSee('so far:')->assertDontSee('Earlier periods on My hours');
})->with(['empty' => [''], 'not a number' => ['abc']]);

it('shows an owner the vacant lot share and a tenant not (#121)', function () {
    WorkHoursRulesFixture::save(['wh.hours_per_period' => '24', 'wh.roles_owing' => 'owner,tenant,family']);
    test()->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    $lot = Lot::factory()->create(['lot_no' => '23']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'Main']);
    $victor = Contact::factory()->inGroup('residents')->create(['first_name' => 'Victor']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $victor->id, 'owned_from' => '2015-01-01']);
    $tess = Contact::factory()->inGroup('residents')->create(['first_name' => 'Tess']);
    Occupancy::factory()->create(['contact_id' => $tess->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2027-01-10', 'moved_out' => null]);

    test()->actingAs($victor);
    // Empty 1 to 9 January: 9 of 181 days of 10 h.
    $this->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee('Work hours, vacant lot share')->assertSee('Jan 2027 – Jun 2027, so far: 0.5 h owed, 0 h done, 0.5 h left');

    test()->actingAs($tess);
    $this->get("/register/lots/{$lot->id}")->assertOk()->assertDontSee('vacant lot share');

    // A reader of the work-hours reports sees the vacant share of any lot.
    test()->actingAs(Contact::factory()->inGroup('auditors')->create());
    $this->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee('Work hours, vacant lot share')->assertSee('so far: 0.5 h owed, 0 h done, 0.5 h left');
});

/** How many times the request read a period's facts: the facts reader queries wh_exemptions once per read. */
function factsReads(Closure $request): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    $reads = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'from `wh_exemptions`'))->count();
    DB::disableQueryLog();

    return $reads;
}

it('reads no work hours for a viewer who could see none on the lot (#121)', function (string $group, ?string $role) {
    [$lot] = hoursScene();
    $viewer = Contact::factory()->inGroup($group)->create();
    if ($role !== null) {
        Occupancy::factory()->create(['contact_id' => $viewer->id, 'household_id' => Household::query()->where('lot_id', $lot->id)->value('id'), 'role' => $role, 'moved_in' => '2027-01-05', 'expected_until' => '2027-02-05']);
    }
    test()->actingAs($viewer);

    $reads = factsReads(fn () => $this->get("/register/lots/{$lot->id}")->assertOk()
        ->assertDontSee('>Work hours</dt>', false)->assertDontSee('so far:'));
    expect($reads)->toBe(0);
})->with([
    'an officer without the reports' => ['convenors', null],
    'a house-sitter on the lot' => ['house-sitters', 'house_sitter'],
]);

it('reads the work hours once for a viewer who sees them (#121)', function () {
    [$lot, $people] = hoursScene();
    test()->actingAs($people['Madeline']);

    $reads = factsReads(fn () => $this->get("/register/lots/{$lot->id}")->assertOk()->assertSee('>Work hours</dt>', false));
    expect($reads)->toBe(1);
});

it('shows a resident only current and upcoming owners and stays, and no lot notes; an officer sees it all (#192)', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $lot = Lot::factory()->create(['notes' => 'Made-up officer note about the lot']);
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    $named = fn (string $first) => Contact::factory()->create(['first_name' => $first, 'last_name' => 'Madeup']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $named('Formerowner')->id, 'owned_from' => '2010-01-01', 'owned_to' => '2020-01-01']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $named('Nowowner')->id, 'owned_from' => '2020-01-01']);
    Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => $named('Formertenant')->id, 'role' => 'tenant', 'moved_in' => '2015-01-01', 'moved_out' => '2019-01-01']);
    Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => $named('Comingtenant')->id, 'role' => 'tenant', 'moved_in' => '2027-03-01']);
    $resident = Contact::factory()->inGroup('residents')->create(['first_name' => 'Nowtenant', 'last_name' => 'Madeup']);
    Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => $resident->id, 'role' => 'tenant', 'moved_in' => '2024-01-01']);

    $this->actingAs($resident)->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee('Nowowner')->assertSee('Nowtenant')->assertSee('Comingtenant')
        ->assertDontSee('Formerowner')->assertDontSee('Formertenant')
        ->assertDontSee('Made-up officer note about the lot');

    lotUser('admin-team');
    $this->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee('Formerowner')->assertSee('Formertenant')->assertSee('Made-up officer note about the lot');
});
