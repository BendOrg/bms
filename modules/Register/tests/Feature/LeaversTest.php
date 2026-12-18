<?php

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Console\NightlyWaiting;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\SettingRegistry;
use Modules\Groups\Models\GroupMembership;
use Modules\Register\Console\Leavers;
use Modules\Register\Contacts\Connection;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Tests\Support\PolicyFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10 10:00', 'Australia/Sydney'));
});

/** The starter groups, and the three leaving settings, from 2026, unless one is left out. */
function lvLeavingSettings(array $except = [], string $graceDays = '7'): void
{
    StarterGroups::ensureAll();
    $lines = ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => 'auditors,bookkeepers', 'core.leaving_grace_days' => $graceDays];
    PolicyFixture::accept('bms-application', array_diff_key($lines, array_flip($except)), '2026-01-01');
}

/** A stay from 2020 that ends (first day not living there) on the given date, or never. */
function lvLeaverStay(Contact $contact, ?string $movedOut = null): Occupancy
{
    return Occupancy::factory()->create(['contact_id' => $contact->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => $movedOut]);
}

function lvRunLeavers(): void
{
    test()->artisan('register:leavers')->assertExitCode(0);
}

it('makes a leaver a leaving user and takes them out of their groups and access groups', function () {
    lvLeavingSettings();
    $leaver = Contact::factory()->inGroup('convenors')->create();
    lvLeaverStay($leaver, '2027-02-15');
    $garden = GroupMembership::factory()->create(['contact_id' => $leaver->id, 'from_date' => '2020-01-01']);
    $finance = GroupMembership::factory()->create(['contact_id' => $leaver->id, 'from_date' => '2020-01-01']);

    lvRunLeavers();

    $leaver->refresh();
    expect($leaver->login)->toBe(LoginKind::LeavingUser)
        ->and($leaver->left_on->toDateString())->toBe('2027-02-14')
        ->and($leaver->active)->toBeTrue()
        // Their groups end on the day they left, not today (#367).
        ->and($garden->fresh()->until_date->toDateString())->toBe('2027-02-14')
        ->and($finance->fresh()->until_date->toDateString())->toBe('2027-02-14')
        ->and($garden->fresh()->withdrawn_at)->toBeNull()
        ->and($leaver->memberships()->count())->toBe(0)
        ->and(AccessGroupMember::query()->current()->where('contact_id', $leaver->id)->count())->toBe(0)
        ->and(AccessGroupMember::query()->where('contact_id', $leaver->id)->sole()->withdrawal_reason)->toBe('left Bend');

    $entry = AuditEntry::where('action', 'login_change')->where('subject_id', $leaver->id)->latest('id')->firstOrFail();
    expect($entry->before_values)->toBe(['login' => 'user'])
        ->and($entry->after_values)->toMatchArray(['login' => 'leaving_user', 'left_on' => '2027-02-14']);
});

it('switches a leaving user off after the set months', function () {
    lvLeavingSettings();
    $leaver = Contact::factory()->create();
    lvLeaverStay($leaver, '2027-02-15');
    lvRunLeavers();
    expect($leaver->fresh()->isLeavingUser())->toBeTrue()->and($leaver->fresh()->active)->toBeTrue();

    // Left on 14 February: three months on is 14 May.
    $this->travelTo(CarbonImmutable::parse('2027-05-13 02:30', 'Australia/Sydney'));
    lvRunLeavers();
    expect($leaver->fresh()->active)->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2027-05-14 02:30', 'Australia/Sydney'));
    lvRunLeavers();
    expect($leaver->fresh()->active)->toBeFalse()
        ->and($leaver->fresh()->login)->toBe(LoginKind::LeavingUser)
        ->and(AuditEntry::where('action', 'switch_off')->where('subject_id', $leaver->id)->count())->toBe(1);
});

it('leaves alone someone whose stay ends in the future', function () {
    lvLeavingSettings(graceDays: '0');
    $tomorrow = Contact::factory()->create();
    lvLeaverStay($tomorrow, '2027-03-11');
    $later = Contact::factory()->create();
    LotOwner::factory()->create(['contact_id' => $later->id, 'owned_to' => '2027-06-01']);
    $today = Contact::factory()->create();
    lvLeaverStay($today, '2027-03-10');

    lvRunLeavers();

    expect($tomorrow->fresh()->login)->toBe(LoginKind::User)
        ->and($later->fresh()->login)->toBe(LoginKind::User)
        // A stay whose first day not living there is today ended yesterday.
        ->and($today->fresh()->login)->toBe(LoginKind::LeavingUser)
        ->and($today->fresh()->left_on->toDateString())->toBe('2027-03-09');
});

it('leaves alone an off-site carer of a resident', function () {
    lvLeavingSettings();
    $mum = Contact::factory()->create();
    $child = Contact::factory()->child($mum)->create();
    lvLeaverStay($child);

    lvRunLeavers();

    expect($mum->fresh()->login)->toBe(LoginKind::User);
});

it('lets a carer leave when the person they look after has left, or the link ended', function () {
    lvLeavingSettings();
    $mum = Contact::factory()->create();
    $child = Contact::factory()->child($mum)->create();
    lvLeaverStay($child, '2027-01-01');
    $dad = Contact::factory()->create();
    $other = Contact::factory()->withoutLogin()->create();
    lvLeaverStay($other);
    CarerLink::factory()->create(['contact_id' => $other->id, 'carer_contact_id' => $dad->id, 'to' => '2027-02-01']);

    lvRunLeavers();

    // The last day both were true: the child's last day on Bend, and the link's last day.
    expect($mum->fresh()->login)->toBe(LoginKind::LeavingUser)
        ->and($mum->fresh()->left_on->toDateString())->toBe('2026-12-31')
        ->and($dad->fresh()->login)->toBe(LoginKind::LeavingUser)
        ->and($dad->fresh()->left_on->toDateString())->toBe('2027-01-31');
});

it('does not connect someone through a carer of a carer', function () {
    lvLeavingSettings();
    $grandma = Contact::factory()->create();
    $mum = Contact::factory()->caredForBy($grandma)->create();
    lvLeaverStay($mum, '2027-01-01');
    $child = Contact::factory()->child($mum)->create();
    lvLeaverStay($child);

    lvRunLeavers();

    // Mum still cares for a resident, so she stays. Grandma cares only for mum, who no longer lives here:
    // mum's own carer link does not count for grandma.
    expect($mum->fresh()->login)->toBe(LoginKind::User)
        ->and($grandma->fresh()->login)->toBe(LoginKind::LeavingUser)
        ->and($grandma->fresh()->left_on->toDateString())->toBe('2026-12-31');
});

it('leaves alone members of the exempt access groups, and system admins', function () {
    lvLeavingSettings();
    $auditor = Contact::factory()->inGroup('auditors')->create();
    $bookkeeper = Contact::factory()->inGroup('residents', 'bookkeepers')->create();
    lvLeaverStay($bookkeeper, '2026-06-01');
    $admin = Contact::factory()->systemAdmin()->create();
    lvLeaverStay($admin, '2026-06-01');
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    lvLeaverStay($treasurer, '2026-06-01');
    // A membership that has ended exempts nobody.
    $former = Contact::factory()->inGroup('bookkeepers')->create();
    lvLeaverStay($former, '2026-06-01');
    AccessGroup::query()->where('key', 'bookkeepers')->sole()->removeMember($former, $admin, 'Stepped down');

    lvRunLeavers();

    expect($auditor->fresh()->login)->toBe(LoginKind::User)
        ->and($bookkeeper->fresh()->login)->toBe(LoginKind::User)
        ->and(AccessGroupMember::query()->current()->where('contact_id', $bookkeeper->id)->count())->toBe(2)
        ->and($admin->fresh()->login)->toBe(LoginKind::SystemAdmin)
        ->and($treasurer->fresh()->login)->toBe(LoginKind::LeavingUser)
        ->and($former->fresh()->login)->toBe(LoginKind::LeavingUser);
});

it('leaves alone contacts that were never connected, organisations, withdrawn contacts and those without a log-in', function () {
    lvLeavingSettings();
    $invited = Contact::factory()->create();
    $movingIn = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $movingIn->id, 'moved_in' => '2027-04-01']);
    $organisation = Contact::factory()->organisation()->create();
    LotOwner::factory()->create(['contact_id' => $organisation->id, 'owned_to' => '2026-01-01']);
    $noLogin = Contact::factory()->withoutLogin()->create();
    lvLeaverStay($noLogin, '2026-01-01');
    $withdrawn = Contact::factory()->create(['active' => false]);
    $withdrawn->withdraw('Typed twice');
    $mistake = Contact::factory()->create();
    lvLeaverStay($mistake, '2026-01-01')->withdraw('Entered by mistake');

    lvRunLeavers();

    expect($invited->fresh()->login)->toBe(LoginKind::User)
        ->and($movingIn->fresh()->login)->toBe(LoginKind::User)
        ->and($organisation->fresh()->login)->toBe(LoginKind::None)
        ->and($organisation->fresh()->left_on)->toBeNull()
        ->and($noLogin->fresh()->login)->toBe(LoginKind::None)
        ->and($noLogin->fresh()->left_on)->toBeNull()
        ->and($withdrawn->fresh()->login)->toBe(LoginKind::None)
        ->and($mistake->fresh()->login)->toBe(LoginKind::User);
});

it('changes nothing when it runs twice', function () {
    lvLeavingSettings();
    $leaver = Contact::factory()->create();
    lvLeaverStay($leaver, '2026-06-01');
    GroupMembership::factory()->create(['contact_id' => $leaver->id, 'from_date' => '2020-01-01']);

    lvRunLeavers();
    expect($leaver->fresh()->isLeavingUser())->toBeTrue()->and($leaver->fresh()->active)->toBeFalse();
    $entries = AuditEntry::count();

    lvRunLeavers();
    expect(AuditEntry::count())->toBe($entries)
        ->and($leaver->fresh()->left_on->toDateString())->toBe('2026-05-31');
});

it('stops with the setting\'s name when a leaving setting is missing', function (string $missing) {
    lvLeavingSettings([$missing]);
    $leaver = Contact::factory()->create();
    lvLeaverStay($leaver, '2026-06-01');

    expect(fn () => $this->artisan('register:leavers'))->toThrow(MissingPolicySetting::class, "'{$missing}'");
    expect($leaver->fresh()->login)->toBe(LoginKind::User);
})->with(['core.leaving_user_months', 'core.groups_not_leaving', 'core.leaving_grace_days']);

it('waits, without failing, while no BMS Application version is in effect (#337)', function () {
    StarterGroups::ensureAll();
    $leaver = Contact::factory()->create();
    lvLeaverStay($leaver, '2026-06-01');

    $this->artisan('register:leavers')
        ->expectsOutputToContain('Waiting for the first BMS Application Policy')
        ->assertSuccessful();

    expect($leaver->fresh()->login)->toBe(LoginKind::User)
        ->and(NightlyWaiting::all())->toHaveKey('register:leavers');
});

it('waits the grace days after the last connected day before making a leaving user (#181)', function () {
    lvLeavingSettings();
    $mover = Contact::factory()->inGroup('convenors')->create();
    // Moved out on 8 March, last day 7 March; today is 10 March, within the seven days.
    lvLeaverStay($mover, '2027-03-08');
    $garden = GroupMembership::factory()->create(['contact_id' => $mover->id, 'from_date' => '2020-01-01']);

    lvRunLeavers();

    expect($mover->fresh()->login)->toBe(LoginKind::User)
        ->and($garden->fresh()->withdrawn_at)->toBeNull()
        ->and($garden->fresh()->until_date)->toBeNull()
        ->and(AccessGroupMember::query()->current()->where('contact_id', $mover->id)->count())->toBe(1);

    // The new home is entered in time: nothing ever happens.
    Occupancy::factory()->create(['contact_id' => $mover->id, 'role' => 'tenant', 'moved_in' => '2027-03-08']);
    $this->travelTo(CarbonImmutable::parse('2027-03-20 10:00', 'Australia/Sydney'));
    lvRunLeavers();
    expect($mover->fresh()->login)->toBe(LoginKind::User);
});

it('makes the leaving user the night after the grace days run out, dated from the last connected day (#181)', function () {
    lvLeavingSettings();
    $leaver = Contact::factory()->create();
    lvLeaverStay($leaver, '2027-03-03'); // last day 2 March; 7 grace days run to 9 March.

    lvRunLeavers();

    expect($leaver->fresh()->login)->toBe(LoginKind::LeavingUser)
        ->and($leaver->fresh()->left_on->toDateString())->toBe('2027-03-02');
});

it('keeps the grace on the last day itself (#181)', function () {
    lvLeavingSettings();
    $leaver = Contact::factory()->create();
    lvLeaverStay($leaver, '2027-03-04'); // last day 3 March; grace to 10 March, today.

    lvRunLeavers();

    expect($leaver->fresh()->login)->toBe(LoginKind::User);
});

it('makes the leaving user at once with no grace days (#181)', function () {
    lvLeavingSettings(graceDays: '0');
    $leaver = Contact::factory()->create();
    lvLeaverStay($leaver, '2027-03-10');

    lvRunLeavers();

    expect($leaver->fresh()->login)->toBe(LoginKind::LeavingUser)
        ->and($leaver->fresh()->left_on->toDateString())->toBe('2027-03-09');
});

it('refuses a grace setting it cannot use (#181)', function () {
    $grace = app(SettingRegistry::class)->find('core.leaving_grace_days')->check;

    expect($grace('0', '2027-01-01'))->toBeNull()
        ->and($grace('14', '2027-01-01'))->toBeNull()
        ->and($grace('90', '2027-01-01'))->toBeNull()
        ->and($grace('91', '2027-01-01'))->not->toBeNull()
        ->and($grace('', '2027-01-01'))->not->toBeNull()
        ->and($grace('-1', '2027-01-01'))->not->toBeNull()
        ->and($grace('1.5', '2027-01-01'))->not->toBeNull();
});

it('stops naming the key when the exempt list names no access group', function () {
    StarterGroups::ensureAll();
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => 'auditors,accountants', 'core.leaving_grace_days' => '7'], '2026-01-01');
    $leaver = Contact::factory()->create();
    lvLeaverStay($leaver, '2026-06-01');

    expect(fn () => $this->artisan('register:leavers'))
        ->toThrow(UnexpectedValueException::class, "Policy setting 'core.groups_not_leaving' names no current access group: 'accountants'.");
    expect($leaver->fresh()->login)->toBe(LoginKind::User);
});

it('stops in the same way when the exempt list names a withdrawn access group', function () {
    StarterGroups::ensureAll();
    StarterGroups::ensure('bookkeepers')->withdraw('Made-up: merged into the Finance Team');
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => 'auditors,bookkeepers', 'core.leaving_grace_days' => '7'], '2026-01-01');
    $leaver = Contact::factory()->create();
    lvLeaverStay($leaver, '2026-06-01');

    expect(fn () => $this->artisan('register:leavers'))
        ->toThrow(UnexpectedValueException::class, "Policy setting 'core.groups_not_leaving' names no current access group: 'bookkeepers'.");
    expect($leaver->fresh()->login)->toBe(LoginKind::User);
    expect(fn () => Leavers::groups('auditors, bookkeepers'))->toThrow(UnexpectedValueException::class, "'bookkeepers'");
});

it('switches a returning contact back on when a system admin makes them a user again', function () {
    Mail::fake();
    lvLeavingSettings();
    $leaver = Contact::factory()->create();
    lvLeaverStay($leaver, '2026-06-01');
    lvRunLeavers();
    expect($leaver->fresh()->active)->toBeFalse();

    $this->actingAs(Contact::factory()->systemAdmin()->create())
        ->post("/contacts/{$leaver->id}/login", ['login' => 'user'])->assertSessionHasNoErrors();

    $leaver->refresh();
    expect($leaver->login)->toBe(LoginKind::User)
        ->and($leaver->active)->toBeTrue()
        ->and($leaver->left_on)->toBeNull();
});

it('is scheduled every night', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains($event->command, 'register:leavers'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('10 1 * * *');
});

it('takes the latest last day of an ownership or stay as the day connection ended', function () {
    $today = CarbonImmutable::parse('2027-03-10');
    $contact = Contact::factory()->create();
    expect(Connection::endedOn($contact, $today, app(PolicySettings::class)))->toBeNull();

    LotOwner::factory()->create(['contact_id' => $contact->id, 'owned_to' => '2026-09-01']);
    lvLeaverStay($contact, '2026-04-01');
    expect(Connection::endedOn($contact, $today, app(PolicySettings::class))?->toDateString())->toBe('2026-08-31');

    lvLeaverStay($contact);
    expect(Connection::endedOn($contact, $today, app(PolicySettings::class)))->toBeNull();
});

it('refuses leaving settings it cannot use', function () {
    $registry = app(SettingRegistry::class);
    $months = $registry->find('core.leaving_user_months')->check;
    $groups = $registry->find('core.groups_not_leaving')->check;
    StarterGroups::ensureAll();

    expect($months('3', '2027-01-01'))->toBeNull()
        ->and($months('0', '2027-01-01'))->not->toBeNull()
        ->and($months('2.5', '2027-01-01'))->not->toBeNull()
        ->and($groups('auditors, bookkeepers', '2027-01-01'))->toBeNull()
        ->and($groups('', '2027-01-01'))->toBeNull()
        ->and($groups('auditors,accountants', '2027-01-01'))->toContain("'accountants'")
        ->and($groups('auditor', '2027-01-01'))->not->toBeNull();
});

it('gives a leaving user set by hand the day they left, and switches them off on time', function () {
    lvLeavingSettings();
    $handSet = Contact::factory()->leavingUser()->create();
    lvLeaverStay($handSet, '2027-02-15');
    $membership = GroupMembership::factory()->create(['contact_id' => $handSet->id, 'from_date' => '2020-01-01']);

    lvRunLeavers();

    $handSet->refresh();
    expect($handSet->login)->toBe(LoginKind::LeavingUser)
        ->and($handSet->left_on->toDateString())->toBe('2027-02-14')
        ->and($handSet->active)->toBeTrue()
        ->and($membership->fresh()->until_date->toDateString())->toBe('2027-02-14')
        ->and(AuditEntry::where('action', 'left_bend')->where('subject_id', $handSet->id)->count())->toBe(1)
        ->and(AuditEntry::where('action', 'login_change')->where('subject_id', $handSet->id)->count())->toBe(0);

    $entries = AuditEntry::count();
    lvRunLeavers();
    expect(AuditEntry::count())->toBe($entries);

    $this->travelTo(CarbonImmutable::parse('2027-05-13 02:30', 'Australia/Sydney'));
    lvRunLeavers();
    expect($handSet->fresh()->active)->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2027-05-14 02:30', 'Australia/Sydney'));
    lvRunLeavers();
    expect($handSet->fresh()->active)->toBeFalse();
});

it('leaves alone a leaving user set by hand who is still connected', function () {
    lvLeavingSettings();
    $stillHere = Contact::factory()->leavingUser()->create();
    lvLeaverStay($stillHere);

    lvRunLeavers();
    $this->travelTo(CarbonImmutable::parse('2028-03-10 02:30', 'Australia/Sydney'));
    lvRunLeavers();

    expect($stillHere->fresh()->left_on)->toBeNull()
        ->and($stillHere->fresh()->active)->toBeTrue()
        ->and($stillHere->fresh()->login)->toBe(LoginKind::LeavingUser);
});

it('gives a leaving user set by hand who was never connected today as the day they left, and switches them off on time', function () {
    lvLeavingSettings();
    $never = Contact::factory()->leavingUser()->create();
    // A user who was never connected (an off-site helper, say) is not a leaver.
    $helper = Contact::factory()->inGroup('residents')->create();

    lvRunLeavers();

    $never->refresh();
    expect($never->login)->toBe(LoginKind::LeavingUser)
        ->and($never->left_on->toDateString())->toBe('2027-03-10')
        ->and($never->active)->toBeTrue()
        ->and(AuditEntry::where('action', 'left_bend')->where('subject_id', $never->id)->count())->toBe(1)
        ->and(AuditEntry::where('action', 'login_change')->where('subject_id', $never->id)->count())->toBe(0)
        ->and($helper->fresh()->login)->toBe(LoginKind::User);

    $entries = AuditEntry::count();
    lvRunLeavers();
    expect(AuditEntry::count())->toBe($entries)->and($never->fresh()->left_on->toDateString())->toBe('2027-03-10');

    $this->travelTo(CarbonImmutable::parse('2027-06-09 02:30', 'Australia/Sydney'));
    lvRunLeavers();
    expect($never->fresh()->active)->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2027-06-10 02:30', 'Australia/Sydney'));
    lvRunLeavers();
    expect($never->fresh()->active)->toBeFalse();
});
