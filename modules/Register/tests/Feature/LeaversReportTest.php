<?php

use Carbon\CarbonImmutable;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Register\Models\Occupancy;
use Modules\Register\Reports\LeaversReport;
use Tests\Support\PolicyFixture;

/*
 * The report of what the nightly leavers job did (#325): officers are not warned before it acts, they read
 * afterwards what it did and why.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10 02:30', 'Australia/Sydney'));
    StarterGroups::ensureAll();
    PolicyFixture::accept('bms-application', [
        'core.leaving_user_months' => '3', 'core.groups_not_leaving' => 'auditors,bookkeepers', 'core.leaving_grace_days' => '7',
    ], '2026-01-01');
    $this->auditor = Contact::factory()->inGroup('auditors')->create(['first_name' => 'Audrey', 'last_name' => 'Auditor']);
});

/** A made-up tenant whose stay ended on 15 February 2027 (last day here the 14th), in one focus group and Convenors. */
function lrLeaver(string $first = 'Lena', string $last = 'Leaver'): Contact
{
    $leaver = Contact::factory()->inGroup('convenors')->create(['first_name' => $first, 'last_name' => $last]);
    Occupancy::factory()->create(['contact_id' => $leaver->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => '2027-02-15']);
    GroupMembership::factory()->create(['contact_id' => $leaver->id, 'group_id' => Group::factory()->create(['name' => 'Made-up Garden'])->id, 'from_date' => '2020-01-01']);

    return $leaver;
}

it('lists a leaver, the groups they left and the log-in switched off, newest first', function () {
    $leaver = lrLeaver();
    $this->artisan('register:leavers')->assertExitCode(0);

    // Left on 14 February: three months on is 14 May.
    $this->travelTo(CarbonImmutable::parse('2027-05-14 02:30', 'Australia/Sydney'));
    $this->artisan('register:leavers')->assertExitCode(0);

    $entry = AuditEntry::where('action', 'login_change')->where('subject_id', $leaver->id)->sole();
    expect($entry->after_values)->toMatchArray(['login' => 'leaving_user', 'left_on' => '2027-02-14', 'last_connected' => '2027-02-14', 'grace_days' => 7])
        ->and($entry->after_values['group_memberships_left'])->toHaveCount(1)
        ->and($entry->after_values['access_memberships_left'])->toHaveCount(1)
        ->and(AuditEntry::where('action', 'switch_off')->where('subject_id', $leaver->id)->sole()->after_values)
        ->toMatchArray(['active' => false, 'months' => 3, 'left_on' => '2027-02-14']);

    $html = $this->actingAs($this->auditor)->get('/register/leavers?from=2027-03-01&to=2027-05-31')->assertOk()
        ->assertSeeInOrder([
            '14 May 2027', 'Lena Leaver', 'Log-in switched off', '3 months after leaving Bend on 14 Feb 2027',
            '10 Mar 2027', 'Lena Leaver', 'Became a leaving user', 'Last connected 14 Feb 2027', '7 grace days',
            'Made-up Garden', 'Convenors',
        ])
        ->getContent();
    expect(substr_count($html, 'data-leaver-event'))->toBe(2);

    $rows = app(LeaversReport::class)->between(CarbonImmutable::parse('2027-03-01'), CarbonImmutable::parse('2027-05-31'));
    expect(array_map(fn ($e) => [$e->kind, $e->contact->name, $e->groupsLeft, $e->accessGroupsLeft], $rows))->toBe([
        ['switched_off', 'Lena Leaver', [], []],
        ['leaving', 'Lena Leaver', ['Made-up Garden'], ['Convenors']],
    ]);
});

it('keeps to the dates asked for', function () {
    lrLeaver();
    $this->artisan('register:leavers')->assertExitCode(0);

    $this->actingAs($this->auditor)->get('/register/leavers?from=2027-03-11&to=2027-03-31')->assertOk()
        ->assertDontSee('Lena Leaver')->assertSee('The leavers job changed nothing in this period.');
    $this->actingAs($this->auditor)->get('/register/leavers')->assertOk()->assertSee('Lena Leaver');
});

it('leaves out a log-in a system admin switched off by hand', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $person = Contact::factory()->create(['first_name' => 'Hand', 'last_name' => 'Off']);
    $this->actingAs($admin)->patch("/contacts/{$person->id}/switch-off", ['reason' => 'Made-up reason'])->assertRedirect();
    expect($person->fresh()->active)->toBeFalse();

    $this->actingAs($this->auditor)->get('/register/leavers')->assertOk()->assertDontSee('data-leaver-event', false);
});

it('refuses someone who may not see the register and its contacts', function () {
    $resident = Contact::factory()->inGroup('residents')->create();
    $this->actingAs($resident)->get('/register/leavers')->assertForbidden();
    // A convenor sees the register but not the contacts and their log-ins.
    $convenor = Contact::factory()->inGroup('convenors')->create();
    $this->actingAs($convenor)->get('/register/leavers')->assertForbidden();
});

it('shows a removed person as Removed person N', function () {
    $leaver = lrLeaver('Rhoda', 'Removed');
    $this->artisan('register:leavers')->assertExitCode(0);
    $leaver->forceFill(['first_name' => null, 'last_name' => null, 'email' => null, 'removed_at' => now()])->save();

    $this->actingAs($this->auditor)->get('/register/leavers')->assertOk()
        ->assertSee("Removed person {$leaver->id}")->assertDontSee('Rhoda');
});

it('is in the Register menu for whoever may open it', function () {
    $this->actingAs($this->auditor)->get('/register')->assertOk()->assertSee('href="/register/leavers"', false);
    $convenor = Contact::factory()->inGroup('convenors')->create();
    $this->actingAs($convenor)->get('/register')->assertOk()->assertDontSee('href="/register/leavers"', false);
});
