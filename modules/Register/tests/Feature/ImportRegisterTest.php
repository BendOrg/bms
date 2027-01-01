<?php

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Import\ImportReport;
use Modules\Core\Import\ImportRun;
use Modules\Core\Import\OldBmsData;
use Modules\Core\Import\PeopleImporter;
use Modules\Core\Logins\SendForgotLink;
use Modules\Core\Mail\PasswordLink;
use Modules\Core\Models\Contact;
use Modules\Register\Import\RegisterImporter;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Tests\Support\OldBmsFixture;

beforeEach(function () {
    // "Today" decides who owns or lives on a lot, so who gets a log-in.
    $this->travelTo('2026-12-28 10:00:00');
});

/** The check of people and register, as the command runs it before a write. */
function irgCheck(array $edits = []): ImportReport
{
    $data = new OldBmsData(OldBmsFixture::folder($edits));
    $report = new ImportReport;
    (new PeopleImporter)->check($data, $report);
    (new RegisterImporter)->check($data, $report);

    return $report;
}

/**
 * People then register, check first and write only when the check found no problem.
 *
 * @return array{0: ImportRun, 1: ImportReport}
 */
function irgWrite(array $edits = [], ?Contact $by = null): array
{
    $data = new OldBmsData(OldBmsFixture::folder($edits));
    $report = new ImportReport;
    (new PeopleImporter)->check($data, $report);
    (new RegisterImporter)->check($data, $report);
    expect($report->problems())->toBe([]);

    $run = new ImportRun($by ?? Contact::factory()->systemAdmin()->create(['email' => 'admin@example.test']), StarterGroups::ensure(StarterGroups::RESIDENTS));
    (new PeopleImporter)->write($data, $report, $run);
    (new RegisterImporter)->write($data, $report, $run);

    return [$run, $report];
}

it('imports lots, owners, households and occupancies with exclusive end dates', function () {
    [$run, $report] = irgWrite();

    $lot1 = $run->find('bend_lot', 1);
    expect($lot1)->toBeInstanceOf(Lot::class)
        ->and($lot1->lot_no)->toBe('1')
        ->and($lot1->households_count)->toBe(2)
        ->and((float) $lot1->unit_entitlement)->toBe(10.0);
    expect($run->find('bend_lot', 3)->lot_no)->toBe('3');

    $eveOwned = LotOwner::query()->where('contact_id', $run->find('user', 5)->id)->sole();
    expect($eveOwned->lot_id)->toBe($run->find('bend_lot', 2)->id)
        ->and($eveOwned->owned_from->toDateString())->toBe('2016-07-01')
        ->and($eveOwned->owned_to->toDateString())->toBe('2018-07-01');
    $finnOwns = LotOwner::query()->where('contact_id', $run->find('user', 7)->id)->sole();
    expect($finnOwns->owned_to)->toBeNull();
    expect(LotOwner::query()->where('contact_id', $run->find('user', 4)->id)->sole()->lot_id)->toBe($run->find('bend_lot', 3)->id);

    $house1A = $run->find('bend_household', 2);
    expect($house1A)->toBeInstanceOf(Household::class)
        ->and($house1A->label)->toBe('1A')
        ->and($house1A->lot_id)->toBe($lot1->id)
        ->and($house1A->fresh()->pays_electricity)->toBeTrue();

    $eveLived = $run->find('bend_household_occupant', 4);
    expect($eveLived)->toBeInstanceOf(Occupancy::class)
        ->and($eveLived->household_id)->toBe($house1A->id)
        ->and($eveLived->contact_id)->toBe($run->find('user', 5)->id)
        ->and($eveLived->moved_in->toDateString())->toBe('2016-07-01')
        ->and($eveLived->moved_out->toDateString())->toBe('2018-06-01');
    expect($run->find('bend_household_occupant', 5)->moved_out)->toBeNull()
        ->and($run->find('bend_household_occupant', 5)->moved_in->toDateString())->toBe('2020-03-01');

    expect($report->counts())->toMatchArray(['lots' => 3, 'lot owners' => 5, 'households' => 4, 'occupancies' => 5, 'log-ins' => 3]);
});

it('fills a blank address and adds the owner notes to the contact', function () {
    $ben = Contact::factory()->withoutLogin()->create(['email' => 'ben.made@example.test', 'address' => null, 'notes' => 'Plays the cello']);
    [$run] = irgWrite();

    $anna = $run->find('user', 1)->fresh();
    expect($anna->address)->toBe('1 Example Lane, Bendtown, 2999, NSW, Australia');
    expect($run->find('user', 7)->fresh()->address)->toBe('PO Box 5, Dormant Street, Elsewhere, 3000, VIC, Australia');
    expect($ben->fresh()->notes)->toBe("Plays the cello\nJoint owner");
    expect($run->find('user', 3)->fresh()->address)->toBeNull(); // Cara owns nothing
});

it('keeps an address the contact already has', function () {
    $anna = Contact::factory()->withoutLogin()->create(['email' => 'anna.made@example.test', 'address' => '9 Kept Road']);
    irgWrite();

    expect($anna->fresh()->address)->toBe('9 Kept Road');
});

it('the longest-standing current owner receives the invoice', function () {
    [$run] = irgWrite(['lot_owners' => function (array $rows) {
        $rows[1]['d_start'] = '2010-01-01'; // Ben has owned lot 1 longer than Anna

        return $rows;
    }]);

    $owners = fn (int $oldUser) => LotOwner::query()->where('contact_id', $run->find('user', $oldUser)->id)->sole();
    expect($owners(2)->receives_invoice)->toBeTrue()
        ->and($owners(1)->receives_invoice)->toBeFalse()
        ->and($owners(7)->receives_invoice)->toBeTrue() // the seller's ended ownership does not hold it
        ->and($owners(5)->receives_invoice)->toBeFalse();
});

it('on equal start days the first old owner receives the invoice', function () {
    [$run] = irgWrite();

    expect(LotOwner::query()->where('contact_id', $run->find('user', 1)->id)->sole()->receives_invoice)->toBeTrue()
        ->and(LotOwner::query()->where('contact_id', $run->find('user', 2)->id)->sole()->receives_invoice)->toBeFalse();
});

it('an occupant who owned the lot on move-in is an owner, others tenants', function () {
    [$run] = irgWrite(['lot_owners' => function (array $rows) {
        $rows[1]['d_start'] = '2016-07-02'; // Ben became an owner the day after he moved in

        return $rows;
    }]);

    $role = fn (int $old) => $run->find('bend_household_occupant', $old)->role;
    expect($role(1))->toBe('owner')   // Anna
        ->and($role(2))->toBe('tenant') // Ben
        ->and($role(3))->toBe('tenant') // Dan
        ->and($role(4))->toBe('tenant') // Eve owned lot 2, not lot 1
        ->and($role(5))->toBe('tenant'); // Cara
});

it('only current residents and owners get a log-in, in the named access group, without invited_at', function () {
    [$run] = irgWrite();
    $residents = StarterGroups::ensure(StarterGroups::RESIDENTS);

    foreach ([1, 2, 3] as $old) {
        $contact = $run->find('user', $old)->fresh();
        expect($contact->login)->toBe(LoginKind::User)
            ->and($contact->active)->toBeTrue()
            ->and($contact->invited_at)->toBeNull()
            ->and($contact->password)->toBeNull()
            ->and($residents->members()->where('contact_id', $contact->id)->count())->toBe(1);
    }
    // Dan has no email, Eve is deleted and gone, Finn's user is inactive. The trust, a group user, is left out.
    expect($run->find('user', 6))->toBeNull();
    foreach ([4, 5, 7] as $old) {
        $contact = $run->find('user', $old)->fresh();
        expect($contact->login)->toBe(LoginKind::None)
            ->and($residents->members()->where('contact_id', $contact->id)->exists())->toBeFalse();
    }
});

it('gives a log-in to who lives there today and not to who moved out yesterday', function () {
    [$run] = irgWrite(['occupants' => function (array $rows) {
        $rows[4]['d_end'] = '2026-12-28'; // Cara's last day is today
        $rows[1]['d_end'] = '2026-12-27'; // Ben left yesterday

        return $rows;
    }, 'lot_owners' => function (array $rows) {
        $rows[1]['d_end'] = '2026-12-27'; // and sold

        return $rows;
    }]);

    expect($run->find('user', 3)->fresh()->login)->toBe(LoginKind::User)
        ->and($run->find('user', 2)->fresh()->login)->toBe(LoginKind::None);
});

it('leaves the log-in and groups of the admin running the import alone', function () {
    $admin = Contact::factory()->systemAdmin()->create(['email' => 'anna.made@example.test']);
    [$run] = irgWrite(by: $admin);

    // Nobody changes their own log-in or group memberships (rule 8), not even through the import.
    expect($run->find('user', 1)->is($admin))->toBeTrue()
        ->and($admin->fresh()->login)->toBe(LoginKind::SystemAdmin)
        ->and(StarterGroups::ensure(StarterGroups::RESIDENTS)->members()->where('contact_id', $admin->id)->exists())->toBeFalse();
});

it('gives a person who shares an email with a group user their own contact and log-in', function () {
    [$run, $report] = irgWrite([
        'people' => function (array $rows) {
            $rows[] = ['id' => '8', 'login' => 'gus', 'first_name' => 'Gus', 'last_name' => 'Trustee', 'email' => 'Trust@Example.test',
                'phone' => null, 'mobile' => null, 'is_active' => '1', 'is_group' => '0', 'is_deleted' => '0'];

            return $rows;
        },
        'occupants' => function (array $rows) {
            $rows[] = ['id' => '6', 'household_id' => '4', 'user_id' => '8', 'd_start' => '2020-01-01', 'd_end' => null, 'pays_electricity' => '0', 'does_workhours' => '1'];

            return $rows;
        },
    ]);

    $gus = $run->find('user', 8)->fresh();
    expect($run->find('user', 6))->toBeNull()
        ->and($gus->isOrganisation())->toBeFalse()
        ->and($gus->login)->toBe(LoginKind::User)
        ->and($run->find('bend_household_occupant', 6)->contact_id)->toBe($gus->id)
        ->and($report->counts()['log-ins'])->toBe(4);
});

it('adds an owner note only when its lines are not already in the notes', function () {
    $ben = Contact::factory()->withoutLogin()->create(['email' => 'ben.made@example.test', 'notes' => 'Joint owner of lot 9']);
    $anna = Contact::factory()->withoutLogin()->create(['email' => 'anna.made@example.test', 'notes' => "Plays the cello\nJoint owner"]);
    irgWrite(['lot_owners' => function (array $rows) {
        $rows[0]['notes'] = 'Joint owner';

        return $rows;
    }]);

    expect($ben->fresh()->notes)->toBe("Joint owner of lot 9\nJoint owner")
        ->and($anna->fresh()->notes)->toBe("Plays the cello\nJoint owner");
});

it('leaves the log-in and groups of a resident already in a read-only group alone, and warns', function () {
    $auditors = StarterGroups::ensure(StarterGroups::AUDITORS);
    $anna = Contact::factory()->inGroup(StarterGroups::AUDITORS)->create(['first_name' => 'Anna', 'last_name' => 'Made', 'email' => 'anna.made@example.test']);
    $ben = Contact::factory()->withoutLogin()->inGroup(StarterGroups::AUDITORS)->create(['first_name' => 'Ben', 'last_name' => 'Made', 'email' => 'ben.made@example.test']);
    $check = irgCheck();

    expect($check->problems())->toBe([])
        ->and($check->warnings())->toContain('people.csv user 1 is Anna Made, who is in Auditors, which only reads: the import leaves their log-in and access groups as they are.')
        ->and($check->warnings())->toContain('people.csv user 2 is Ben Made, who is in Auditors, which only reads: the import leaves their log-in and access groups as they are.');

    [$run, $report] = irgWrite();
    $residents = StarterGroups::ensure(StarterGroups::RESIDENTS);

    expect($run->find('user', 1)->is($anna))->toBeTrue()
        ->and($anna->fresh()->login)->toBe(LoginKind::User)
        ->and($ben->fresh()->login)->toBe(LoginKind::None)
        ->and($residents->members()->whereIn('contact_id', [$anna->id, $ben->id])->exists())->toBeFalse()
        ->and($auditors->members()->whereIn('contact_id', [$anna->id, $ben->id])->count())->toBe(2)
        ->and($report->warnings())->toContain('Anna Made is in Auditors, which only reads: their log-in and access groups were left as they are.')
        ->and($report->counts()['log-ins'])->toBe(1); // Cara only
});

it('does not warn about a read-only member who will get no log-in', function () {
    Contact::factory()->inGroup(StarterGroups::AUDITORS)->create(['email' => 'finn.dormant@example.test']); // Finn's old user is inactive

    expect(implode(' ', irgCheck()->warnings()))->not->toContain('only reads');
});

it('adds nobody twice to the access group', function () {
    $ben = Contact::factory()->create(['email' => 'ben.made@example.test']); // a user in Residents already
    [, $report] = irgWrite();

    expect($ben->fresh()->login)->toBe(LoginKind::User)
        ->and(StarterGroups::ensure(StarterGroups::RESIDENTS)->members()->where('contact_id', $ben->id)->count())->toBe(1);
    expect($report->counts()['log-ins'])->toBe(2);
});

it('imports a blank unit entitlement as 0, with one warning, and refuses one that is not a number', function () {
    $blank = ['lots' => function (array $rows) {
        $rows[0]['unit_entitlement'] = '';
        $rows[1]['unit_entitlement'] = null;

        return $rows;
    }];
    $report = irgCheck(['lots' => function (array $rows) {
        $rows[2]['unit_entitlement'] = 'eight';

        return $rows;
    }]);
    expect($report->problems())->toBe(['lots.csv lot 3 (id 3) has a unit entitlement that is not a number: eight.']);

    $report = irgCheck($blank);
    expect($report->problems())->toBe([])
        ->and($report->warnings())->toContain('lots.csv has 2 lots with no unit entitlement: they are imported with 0. Set each on its lot page afterwards.');

    [$run] = irgWrite($blank);
    expect((string) $run->find('bend_lot', 1)->fresh()->unit_entitlement)->toBe('0.00')
        ->and((string) $run->find('bend_lot', 2)->fresh()->unit_entitlement)->toBe('0.00');
});

it('a negative or too large unit entitlement says so', function () {
    $report = irgCheck(['lots' => function (array $rows) {
        $rows[1]['unit_entitlement'] = '-1';
        $rows[2]['unit_entitlement'] = '1000000';

        return $rows;
    }]);

    expect($report->problems())->toBe([
        'lots.csv lot 2 (id 2) has a negative unit entitlement: -1.',
        'lots.csv lot 3 (id 3) has a unit entitlement too large to keep (at most 999999.99): 1000000.',
    ]);
});

it('a blank reference is a problem of its own', function () {
    $report = irgCheck([
        'lot_owners' => function (array $rows) {
            $rows[0]['lot_id'] = null;
            $rows[1]['user_id'] = null;

            return $rows;
        },
        'households' => function (array $rows) {
            $rows[0]['lot_id'] = null;

            return $rows;
        },
        'occupants' => function (array $rows) {
            $rows[0]['household_id'] = null;

            return $rows;
        },
    ]);

    expect($report->problems())->toBe([
        'lot_owners.csv owner 1 has no lot.',
        'lot_owners.csv owner 2 has no user.',
        'households.csv household 1 (id 1) has no lot.',
        'occupants.csv occupant 1 has no household.',
    ]);
});

it('a stay or an ownership of a group user, which the import leaves out, is a problem', function () {
    $problems = irgCheck([
        'lot_owners' => function (array $rows) {
            $rows[0]['user_id'] = '6';

            return $rows;
        },
        'occupants' => function (array $rows) {
            $rows[4]['user_id'] = '6'; // the trust lives in house 2

            return $rows;
        },
    ])->problems();

    expect($problems)->toContain('lot_owners.csv owner 1 names group user 6, which the import leaves out (in the old BMS it was an access group).')
        ->toContain('occupants.csv occupant 5 names group user 6, which the import leaves out (in the old BMS it was an access group).');
});

it('warns about a lot whose current owners all have an end date', function () {
    $warnings = irgCheck([
        'lot_owners' => function (array $rows) {
            $rows[3]['d_end'] = '2027-06-30'; // Finn sells lot 2 next year

            return $rows;
        },
    ])->warnings();

    expect($warnings)->toContain('lots.csv lot 2 (id 2) has current owners, but every ownership has an end date: nobody will receive its invoices until one is ticked by hand.')
        ->not->toContain('lots.csv lot 1 (id 1) has current owners, but every ownership has an end date: nobody will receive its invoices until one is ticked by hand.');
});

it('a reference to an id not in its file is a problem', function () {
    $report = irgCheck([
        'lot_owners' => function (array $rows) {
            $rows[0]['lot_id'] = '99';
            $rows[1]['user_id'] = '98';

            return $rows;
        },
        'households' => function (array $rows) {
            $rows[0]['lot_id'] = '97';

            return $rows;
        },
        'occupants' => function (array $rows) {
            $rows[0]['household_id'] = '96';
            $rows[1]['user_id'] = '95';

            return $rows;
        },
    ]);

    expect($report->problems())->toBe([
        'lot_owners.csv owner 1 names lot id 99, which is not in lots.csv.',
        'lot_owners.csv owner 2 names user 98, who is not in people.csv.',
        'households.csv household 1 (id 1) names lot id 97, which is not in lots.csv.',
        'occupants.csv occupant 1 names household id 96, which is not in households.csv.',
        'occupants.csv occupant 2 names user 95, who is not in people.csv.',
    ]);
});

it('an owner or occupant without a start, or ending before it, is a problem', function () {
    $report = irgCheck([
        'lot_owners' => function (array $rows) {
            $rows[0]['d_start'] = null;
            $rows[1]['d_end'] = '2016-06-30';

            return $rows;
        },
        'occupants' => function (array $rows) {
            $rows[0]['d_start'] = null;
            $rows[1]['d_end'] = '2016-06-30';
            $rows[2]['d_start'] = '0000-00-00';

            return $rows;
        },
    ]);

    expect($report->problems())->toBe([
        'lot_owners.csv owner 1 has no start date.',
        'lot_owners.csv owner 2 ends (2016-06-30) before it starts (2016-07-01).',
        'occupants.csv occupant 1 has no start date.',
        'occupants.csv occupant 2 ends (2016-06-30) before it starts (2016-07-01).',
        'occupants.csv occupant 3 has a start date that is not a date: 0000-00-00.',
    ]);
});

it('takes the date part of a date and time', function () {
    [$run] = irgWrite(['occupants' => function (array $rows) {
        $rows[3]['d_start'] = '2016-07-01 00:00:00';
        $rows[3]['d_end'] = '2018-05-31 00:00:00';

        return $rows;
    }]);

    expect($run->find('bend_household_occupant', 4)->moved_out->toDateString())->toBe('2018-06-01');
});

it('needs the columns of its files', function () {
    $folder = OldBmsFixture::folder();
    file_put_contents("$folder/lots.csv", "id,lot_number\n1,1\n");
    $report = new ImportReport;
    (new RegisterImporter)->check(new OldBmsData($folder), $report);

    expect($report->problems())->toContain('lots has no column unit_entitlement.');
});

it('a register that is not empty is a problem', function () {
    Lot::factory()->create();

    expect(irgCheck()->problems())->toBe(['The register is not empty: it already holds lots, owners or occupancies. The import needs an empty register.']);
});

it('a withdrawn lot does not make the register non-empty', function () {
    Lot::factory()->create()->withdraw('Entered by mistake');

    expect(irgCheck()->problems())->toBe([]);
});

it('warns about is_chl households and lots with several current owners', function () {
    $warnings = irgCheck()->warnings();

    expect($warnings)->toContain('lots.csv lot 1 (id 1) has 2 current owners: the longest-standing (the lowest id on a tie) will receive the invoices.')
        ->toContain('households.csv household 3 (id 4) on lot 3 is marked is_chl, but nobody owns the lot today who could be an organisation: set it up as an organisation lot by hand.')
        ->not->toContain('lots.csv lot 2 (id 2) has 2 current owners: the longest-standing (the lowest id on a tie) will receive the invoices.');
});

it('the check writes nothing', function () {
    $contacts = Contact::count();
    irgCheck();

    expect(Lot::count() + LotOwner::count() + Household::count() + Occupancy::count())->toBe(0)
        ->and(Contact::count())->toBe($contacts);
});

it('an imported resident can ask for a password link with their email in another case', function () {
    Mail::fake();
    [$run] = irgWrite();
    $anna = $run->find('user', 1)->fresh();
    expect($anna->password)->toBeNull();

    Queue::fake();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40'])
        ->from('/password/forgot')
        ->post(route('core.password.forgot'), ['email' => 'ANNA.MADE@example.test'])
        ->assertRedirect('/password/forgot')
        ->assertSessionHasNoErrors();
    Queue::assertPushed(SendForgotLink::class, fn (SendForgotLink $job) => $job->contactId === $anna->id);

    (new SendForgotLink($anna->id))->handle();
    $sent = Mail::sent(PasswordLink::class)->sole();
    expect($sent->hasTo('anna.made@example.test'))->toBeTrue();
    parse_str((string) parse_url($sent->url, PHP_URL_QUERY), $query);
    $token = basename((string) parse_url($sent->url, PHP_URL_PATH));

    $this->get('/password/set/'.$token.'?email='.urlencode($query['email']))->assertOk();
    $this->post('/password/set', ['token' => $token, 'email' => $query['email'], 'password' => 'a-long-enough-pass', 'password_confirmation' => 'a-long-enough-pass'])
        ->assertRedirect('/login')
        ->assertSessionHasNoErrors();

    expect($anna->fresh()->password)->not->toBeNull()
        ->and($anna->fresh()->password_set_at)->not->toBeNull();
});

describe('the owner of lots marked is_chl (#449)', function () {
    beforeEach(function () {
        // Dan, who owns lot 3, never lived anywhere, and has an email that would bring a log-in.
        $this->edits = [
            'occupants' => fn (array $rows) => array_values(array_filter($rows, fn (array $r) => $r['user_id'] !== '4')),
            'people' => fn (array $rows) => array_map(fn (array $r) => $r['id'] === '4' ? ['first_name' => 'Made-up Housing', 'last_name' => null, 'email' => 'housing@example.test'] + $r : $r, $rows),
        ];
    });

    it('comes in as an organisation with no log-in, and keeps its email', function () {
        [$run, $report] = irgWrite($this->edits);

        $owner = $run->find('user', 4)->fresh();
        expect($owner->organisation_name)->toBe('Made-up Housing')
            ->and([$owner->first_name, $owner->last_name])->toBe([null, null])
            ->and($owner->email)->toBe('housing@example.test')
            ->and($owner->login)->toBe(LoginKind::None)
            ->and($owner->accessGroups()->count())->toBe(0)
            ->and(LotOwner::query()->where('contact_id', $owner->id)->sole()->receives_invoice)->toBeTrue()
            ->and($report->counts())->toMatchArray(['organisations' => 1]);
    });

    it('is announced by the check', function () {
        expect(irgCheck($this->edits)->warnings())
            ->toContain('people.csv user 4 owns what is marked is_chl (lot 3): imported as an organisation, with no log-in. Name the person Bend writes to on its contact page.');
    });

    it('stays a person when they lived on a lot', function () {
        [$run] = irgWrite();

        expect($run->find('user', 4)->fresh()->isOrganisation())->toBeFalse();
    });

    it('stays a person when they have a log-in already, such as the one running the import', function () {
        $admin = Contact::factory()->systemAdmin()->create(['email' => 'housing@example.test']);
        irgWrite($this->edits, $admin);

        expect($admin->fresh()->isOrganisation())->toBeFalse()->and($admin->fresh()->login)->toBe(LoginKind::SystemAdmin);
    });
});

it('brings in as an organisation whoever owns a lot, never lived on one and has no last name (#451)', function () {
    // Finn owns lot 2, which is not marked is_chl.
    $edit = fn (array $change): array => ['people' => fn (array $rows) => array_map(fn (array $r) => $r['id'] === '7' ? $change + $r : $r, $rows)];
    $organisation = $edit(['first_name' => 'MADEUP', 'last_name' => null, 'is_active' => '1']);

    [$run] = irgWrite($organisation);
    $owner = $run->find('user', 7)->fresh();
    expect($owner->organisation_name)->toBe('MADEUP')->and($owner->login)->toBe(LoginKind::None);
});

it('keeps a landlord with a last name a person (#451)', function () {
    [$run] = irgWrite();

    expect($run->find('user', 7)->fresh()->isOrganisation())->toBeFalse();
});

it('announces such an organisation in the check (#451)', function () {
    expect(irgCheck(['people' => fn (array $rows) => array_map(fn (array $r) => $r['id'] === '7' ? ['last_name' => null] + $r : $r, $rows)])->warnings())
        ->toContain('people.csv user 7 owns a lot, never lived on one and has no last name: imported as an organisation, with no log-in. Name the person Bend writes to on its contact page.');
});
