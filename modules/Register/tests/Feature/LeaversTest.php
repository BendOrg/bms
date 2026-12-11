<?php

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicySetting;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\SettingRegistry;
use Modules\Register\Contacts\Connection;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10 10:00', 'Australia/Sydney'));
});

/** The two leaving settings, from 2026, unless one is left out. */
function leavingSettings(array $except = []): void
{
    $lines = ['core.former_resident_months' => '3', 'core.levels_not_leaving' => 'auditor,bookkeeper'];
    foreach (array_diff_key($lines, array_flip($except)) as $key => $value) {
        (new PolicySetting(['setting_key' => $key, 'value' => $value, 'effective_from' => '2026-01-01', 'decision_ref' => 'Test']))->save();
    }
}

/** A stay from 2020 that ends (first day not living there) on the given date, or never. */
function leaverStay(Contact $contact, ?string $movedOut = null): Occupancy
{
    return Occupancy::factory()->create(['contact_id' => $contact->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => $movedOut]);
}

function runLeavers(): void
{
    test()->artisan('register:leavers')->assertExitCode(0);
}

it('makes a leaver a former resident and takes them out of their groups', function () {
    leavingSettings();
    $leaver = Contact::factory()->level(AccessLevel::Convenor)->create();
    leaverStay($leaver, '2027-02-15');
    $garden = GroupMembership::create(['contact_id' => $leaver->id, 'group_id' => Group::factory()->create()->id]);
    $finance = GroupMembership::create(['contact_id' => $leaver->id, 'group_id' => Group::factory()->create()->id]);

    runLeavers();

    $leaver->refresh();
    expect($leaver->access_level)->toBe(AccessLevel::FormerResident)
        ->and($leaver->left_on->toDateString())->toBe('2027-02-14')
        ->and($leaver->active)->toBeTrue()
        ->and($garden->fresh()->withdrawal_reason)->toBe('left Bend')
        ->and($finance->fresh()->withdrawal_reason)->toBe('left Bend')
        ->and($leaver->memberships()->count())->toBe(0);

    $entry = AuditEntry::where('action', 'level_change')->where('subject_id', $leaver->id)->latest('id')->firstOrFail();
    expect($entry->before_values)->toBe(['access_level' => 'convenor'])
        ->and($entry->after_values)->toMatchArray(['access_level' => 'former_resident', 'left_on' => '2027-02-14']);
});

it('switches a former resident off after the set months', function () {
    leavingSettings();
    $leaver = Contact::factory()->create();
    leaverStay($leaver, '2027-02-15');
    runLeavers();
    expect($leaver->fresh()->isFormerResident())->toBeTrue()->and($leaver->fresh()->active)->toBeTrue();

    // Left on 14 February: three months on is 14 May.
    $this->travelTo(CarbonImmutable::parse('2027-05-13 02:30', 'Australia/Sydney'));
    runLeavers();
    expect($leaver->fresh()->active)->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2027-05-14 02:30', 'Australia/Sydney'));
    runLeavers();
    expect($leaver->fresh()->active)->toBeFalse()
        ->and($leaver->fresh()->access_level)->toBe(AccessLevel::FormerResident)
        ->and(AuditEntry::where('action', 'switch_off')->where('subject_id', $leaver->id)->count())->toBe(1);
});

it('leaves alone someone whose stay ends in the future', function () {
    leavingSettings();
    $tomorrow = Contact::factory()->create();
    leaverStay($tomorrow, '2027-03-11');
    $later = Contact::factory()->create();
    LotOwner::factory()->create(['contact_id' => $later->id, 'owned_to' => '2027-06-01']);
    $today = Contact::factory()->create();
    leaverStay($today, '2027-03-10');

    runLeavers();

    expect($tomorrow->fresh()->access_level)->toBe(AccessLevel::Neighbour)
        ->and($later->fresh()->access_level)->toBe(AccessLevel::Neighbour)
        // A stay whose first day not living there is today ended yesterday.
        ->and($today->fresh()->access_level)->toBe(AccessLevel::FormerResident)
        ->and($today->fresh()->left_on->toDateString())->toBe('2027-03-09');
});

it('leaves alone an off-site carer of a resident', function () {
    leavingSettings();
    $mum = Contact::factory()->create();
    $child = Contact::factory()->child($mum)->create();
    leaverStay($child);

    runLeavers();

    expect($mum->fresh()->access_level)->toBe(AccessLevel::Neighbour);
});

it('lets a carer leave when the person they look after has left, or the link ended', function () {
    leavingSettings();
    $mum = Contact::factory()->create();
    $child = Contact::factory()->child($mum)->create();
    leaverStay($child, '2027-01-01');
    $dad = Contact::factory()->create();
    $other = Contact::factory()->withoutLogin()->create();
    leaverStay($other);
    CarerLink::factory()->create(['contact_id' => $other->id, 'carer_contact_id' => $dad->id, 'to' => '2027-02-01']);

    runLeavers();

    // The last day both were true: the child's last day on Bend, and the link's last day.
    expect($mum->fresh()->access_level)->toBe(AccessLevel::FormerResident)
        ->and($mum->fresh()->left_on->toDateString())->toBe('2026-12-31')
        ->and($dad->fresh()->access_level)->toBe(AccessLevel::FormerResident)
        ->and($dad->fresh()->left_on->toDateString())->toBe('2027-01-31');
});

it('does not connect someone through a carer of a carer', function () {
    leavingSettings();
    $grandma = Contact::factory()->create();
    $mum = Contact::factory()->caredForBy($grandma)->create();
    leaverStay($mum, '2027-01-01');
    $child = Contact::factory()->child($mum)->create();
    leaverStay($child);

    runLeavers();

    // Mum still cares for a resident, so she stays. Grandma cares only for mum, who no longer lives here:
    // mum's own carer link does not count for grandma.
    expect($mum->fresh()->access_level)->toBe(AccessLevel::Neighbour)
        ->and($grandma->fresh()->access_level)->toBe(AccessLevel::FormerResident)
        ->and($grandma->fresh()->left_on->toDateString())->toBe('2026-12-31');
});

it('leaves alone the exempt levels', function () {
    leavingSettings();
    $auditor = Contact::factory()->level(AccessLevel::Auditor)->create();
    $bookkeeper = Contact::factory()->level(AccessLevel::Bookkeeper)->create();
    leaverStay($bookkeeper, '2026-06-01');
    $treasurer = Contact::factory()->level(AccessLevel::Treasurer)->create();
    leaverStay($treasurer, '2026-06-01');

    runLeavers();

    expect($auditor->fresh()->access_level)->toBe(AccessLevel::Auditor)
        ->and($bookkeeper->fresh()->access_level)->toBe(AccessLevel::Bookkeeper)
        ->and($treasurer->fresh()->access_level)->toBe(AccessLevel::FormerResident);
});

it('leaves alone contacts that were never connected, organisations, withdrawn contacts and those without a log-in', function () {
    leavingSettings();
    $invited = Contact::factory()->create();
    $movingIn = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $movingIn->id, 'moved_in' => '2027-04-01']);
    $organisation = Contact::factory()->organisation()->create();
    LotOwner::factory()->create(['contact_id' => $organisation->id, 'owned_to' => '2026-01-01']);
    $noLogin = Contact::factory()->withoutLogin()->create();
    leaverStay($noLogin, '2026-01-01');
    $withdrawn = Contact::factory()->create(['active' => false]);
    $withdrawn->withdraw('Typed twice');
    $mistake = Contact::factory()->create();
    leaverStay($mistake, '2026-01-01')->withdraw('Entered by mistake');

    runLeavers();

    expect($invited->fresh()->access_level)->toBe(AccessLevel::Neighbour)
        ->and($movingIn->fresh()->access_level)->toBe(AccessLevel::Neighbour)
        ->and($organisation->fresh()->access_level)->toBe(AccessLevel::None)
        ->and($organisation->fresh()->left_on)->toBeNull()
        ->and($noLogin->fresh()->access_level)->toBe(AccessLevel::None)
        ->and($noLogin->fresh()->left_on)->toBeNull()
        ->and($withdrawn->fresh()->access_level)->toBe(AccessLevel::None)
        ->and($mistake->fresh()->access_level)->toBe(AccessLevel::Neighbour);
});

it('changes nothing when it runs twice', function () {
    leavingSettings();
    $leaver = Contact::factory()->create();
    leaverStay($leaver, '2026-06-01');
    GroupMembership::create(['contact_id' => $leaver->id, 'group_id' => Group::factory()->create()->id]);

    runLeavers();
    expect($leaver->fresh()->isFormerResident())->toBeTrue()->and($leaver->fresh()->active)->toBeFalse();
    $entries = AuditEntry::count();

    runLeavers();
    expect(AuditEntry::count())->toBe($entries)
        ->and($leaver->fresh()->left_on->toDateString())->toBe('2026-05-31');
});

it('stops with the setting\'s name when a leaving setting is missing', function (string $missing) {
    leavingSettings([$missing]);
    $leaver = Contact::factory()->create();
    leaverStay($leaver, '2026-06-01');

    expect(fn () => $this->artisan('register:leavers'))->toThrow(MissingPolicySetting::class, "'{$missing}'");
    expect($leaver->fresh()->access_level)->toBe(AccessLevel::Neighbour);
})->with(['core.former_resident_months', 'core.levels_not_leaving']);

it('switches a returning contact back on when the Secretary gives them a level', function () {
    Mail::fake();
    leavingSettings();
    $leaver = Contact::factory()->create();
    leaverStay($leaver, '2026-06-01');
    runLeavers();
    expect($leaver->fresh()->active)->toBeFalse();

    $this->actingAs(Contact::factory()->level(AccessLevel::Secretary)->create())
        ->patch("/contacts/{$leaver->id}/level", ['access_level' => 'neighbour'])->assertSessionHasNoErrors();

    $leaver->refresh();
    expect($leaver->access_level)->toBe(AccessLevel::Neighbour)
        ->and($leaver->active)->toBeTrue()
        ->and($leaver->left_on)->toBeNull();
});

it('is scheduled every night', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains($event->command, 'register:leavers'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('30 2 * * *');
});

it('takes the latest last day of an ownership or stay as the day connection ended', function () {
    $today = CarbonImmutable::parse('2027-03-10');
    $contact = Contact::factory()->create();
    expect(Connection::endedOn($contact, $today))->toBeNull();

    LotOwner::factory()->create(['contact_id' => $contact->id, 'owned_to' => '2026-09-01']);
    leaverStay($contact, '2026-04-01');
    expect(Connection::endedOn($contact, $today)?->toDateString())->toBe('2026-08-31');

    leaverStay($contact);
    expect(Connection::endedOn($contact, $today))->toBeNull();
});

it('refuses leaving settings it cannot use', function () {
    $registry = app(SettingRegistry::class);
    $months = $registry->find('core.former_resident_months')->check;
    $levels = $registry->find('core.levels_not_leaving')->check;

    expect($months('3', '2027-01-01'))->toBeNull()
        ->and($months('0', '2027-01-01'))->not->toBeNull()
        ->and($months('2.5', '2027-01-01'))->not->toBeNull()
        ->and($levels('auditor, bookkeeper', '2027-01-01'))->toBeNull()
        ->and($levels('', '2027-01-01'))->toBeNull()
        ->and($levels('auditor,accountant', '2027-01-01'))->toContain("'accountant'")
        ->and($levels('former_resident', '2027-01-01'))->not->toBeNull();
});

it('gives a Former resident set by hand the day they left, and switches them off on time', function () {
    leavingSettings();
    $handSet = Contact::factory()->level(AccessLevel::FormerResident)->create();
    leaverStay($handSet, '2027-02-15');
    $membership = GroupMembership::create(['contact_id' => $handSet->id, 'group_id' => Group::factory()->create()->id]);

    runLeavers();

    $handSet->refresh();
    expect($handSet->access_level)->toBe(AccessLevel::FormerResident)
        ->and($handSet->left_on->toDateString())->toBe('2027-02-14')
        ->and($handSet->active)->toBeTrue()
        ->and($membership->fresh()->withdrawal_reason)->toBe('left Bend')
        ->and(AuditEntry::where('action', 'left_bend')->where('subject_id', $handSet->id)->count())->toBe(1)
        ->and(AuditEntry::where('action', 'level_change')->where('subject_id', $handSet->id)->count())->toBe(0);

    $entries = AuditEntry::count();
    runLeavers();
    expect(AuditEntry::count())->toBe($entries);

    $this->travelTo(CarbonImmutable::parse('2027-05-13 02:30', 'Australia/Sydney'));
    runLeavers();
    expect($handSet->fresh()->active)->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2027-05-14 02:30', 'Australia/Sydney'));
    runLeavers();
    expect($handSet->fresh()->active)->toBeFalse();
});

it('leaves alone a Former resident set by hand who is still connected', function () {
    leavingSettings();
    $stillHere = Contact::factory()->level(AccessLevel::FormerResident)->create();
    leaverStay($stillHere);

    runLeavers();
    $this->travelTo(CarbonImmutable::parse('2028-03-10 02:30', 'Australia/Sydney'));
    runLeavers();

    expect($stillHere->fresh()->left_on)->toBeNull()
        ->and($stillHere->fresh()->active)->toBeTrue()
        ->and($stillHere->fresh()->access_level)->toBe(AccessLevel::FormerResident);
});

it('gives a Former resident set by hand who was never connected today as the day they left, and switches them off on time', function () {
    leavingSettings();
    $never = Contact::factory()->level(AccessLevel::FormerResident)->create();
    // Someone at another level who was never connected (an off-site helper, say) is not a leaver.
    $helper = Contact::factory()->level(AccessLevel::Neighbour)->create();

    runLeavers();

    $never->refresh();
    expect($never->access_level)->toBe(AccessLevel::FormerResident)
        ->and($never->left_on->toDateString())->toBe('2027-03-10')
        ->and($never->active)->toBeTrue()
        ->and(AuditEntry::where('action', 'left_bend')->where('subject_id', $never->id)->count())->toBe(1)
        ->and(AuditEntry::where('action', 'level_change')->where('subject_id', $never->id)->count())->toBe(0)
        ->and($helper->fresh()->access_level)->toBe(AccessLevel::Neighbour);

    $entries = AuditEntry::count();
    runLeavers();
    expect(AuditEntry::count())->toBe($entries)->and($never->fresh()->left_on->toDateString())->toBe('2027-03-10');

    $this->travelTo(CarbonImmutable::parse('2027-06-09 02:30', 'Australia/Sydney'));
    runLeavers();
    expect($never->fresh()->active)->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2027-06-10 02:30', 'Australia/Sydney'));
    runLeavers();
    expect($never->fresh()->active)->toBeFalse();
});
