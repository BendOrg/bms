<?php

use Modules\Core\Import\ImportReport;
use Modules\Core\Import\ImportRun;
use Modules\Core\Import\OldBmsData;
use Modules\Core\Import\PeopleImporter;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use Tests\Support\OldBmsFixture;

function peopleWrite(array $edits = []): array
{
    $data = new OldBmsData(OldBmsFixture::folder($edits));
    $report = new ImportReport;
    $run = new ImportRun(Contact::factory()->systemAdmin()->create(['email' => 'admin@example.test']), AccessGroup::factory()->create());
    (new PeopleImporter)->write($data, $report, $run);

    return [$run, $report];
}

function peopleCheck(array $edits = []): ImportReport
{
    $report = new ImportReport;
    (new PeopleImporter)->check(new OldBmsData(OldBmsFixture::folder($edits)), $report);

    return $report;
}

it('imports each person once', function () {
    [$run, $report] = peopleWrite();

    foreach ([1, 2, 3, 4, 5, 7] as $id) {
        expect($run->find('user', $id))->toBeInstanceOf(Contact::class);
    }
    $anna = $run->find('user', 1);
    expect($anna->first_name)->toBe('Anna')
        ->and($anna->last_name)->toBe('Made')
        ->and($anna->email)->toBe('anna.made@example.test')
        ->and($anna->phone)->toBe('02 5550 0101')
        ->and($anna->mobile)->toBe('0400 000 101');
    expect($run->find('user', 4)->email)->toBeNull();
    expect($run->find('user', 5)->first_name)->toBe('Eve');
    expect(Contact::where('first_name', 'Anna')->count())->toBe(1)
        ->and($report->counts()['contacts'])->toBe(6); // seven users, less the group user
});

it('reuses the existing admin by email in any case and fills only blanks', function () {
    $admin = Contact::factory()->create(['first_name' => 'Boss', 'last_name' => 'Person', 'email' => ' Anna.MADE@Example.test ', 'phone' => null, 'mobile' => '0411 111 111']);
    $before = Contact::count();
    $data = new OldBmsData(OldBmsFixture::folder());
    $run = new ImportRun(Contact::factory()->systemAdmin()->create(), AccessGroup::factory()->create());
    (new PeopleImporter)->write($data, new ImportReport, $run);

    expect($run->find('user', 1)->is($admin))->toBeTrue();
    $admin->refresh();
    expect($admin->first_name)->toBe('Boss')
        ->and($admin->mobile)->toBe('0411 111 111')
        ->and($admin->phone)->toBe('02 5550 0101');
    expect(Contact::count())->toBe($before + 1 + 5); // the run's admin and the five other people (the group user is left out)
});

it('leaves out a group user, an access group in the old BMS, and says so', function () {
    [$run, $report] = peopleWrite();

    expect($run->find('user', 6))->toBeNull()
        ->and(Contact::query()->where('email', 'trust@example.test')->exists())->toBeFalse()
        ->and($report->warnings())->toContain('people.csv user 6 (trust) is a group user, an access group in the old BMS: left out.');
});

it('two active people with one email are a problem', function () {
    $report = peopleCheck(['people' => function (array $rows) {
        $rows[1]['email'] = 'ANNA.made@example.test ';

        return $rows;
    }]);

    expect($report->problems())->toHaveCount(1)
        ->and($report->problems()[0])->toContain('1')->toContain('2')->toContain('anna.made@example.test');
});

it('reports a deleted user who shares an active user\'s email', function () {
    $report = peopleCheck(['people' => function (array $rows) {
        $rows[4]['email'] = 'Cara.Tenant@example.test'; // Eve, deleted

        return $rows;
    }]);

    expect($report->problems())->toHaveCount(1)
        ->and($report->problems()[0])->toContain('users 3 and 5')->toContain('cara.tenant@example.test');
});

it('reports an inactive user who shares an active user\'s email', function () {
    $report = peopleCheck(['people' => function (array $rows) {
        $rows[6]['email'] = $rows[0]['email']; // Finn, inactive

        return $rows;
    }]);

    expect($report->problems())->toHaveCount(1)
        ->and($report->problems()[0])->toContain('users 1 and 7')->toContain('anna.made@example.test');
});

it('names every user who shares one email in one problem', function () {
    $report = peopleCheck(['people' => function (array $rows) {
        $rows[4]['email'] = $rows[0]['email'];
        $rows[6]['email'] = $rows[0]['email'];

        return $rows;
    }]);

    expect($report->problems())->toHaveCount(1)
        ->and($report->problems()[0])->toContain('users 1, 5 and 7');
});

it('does not count a group user as a duplicate', function () {
    $report = peopleCheck(['people' => function (array $rows) {
        $rows[5]['email'] = $rows[0]['email']; // group

        return $rows;
    }]);

    expect($report->problems())->toBe([]);
});

it('reports a value too long for its column, naming the user', function () {
    $report = peopleCheck(['people' => function (array $rows) {
        $rows[0]['first_name'] = str_repeat('é', 101);
        $rows[1]['last_name'] = str_repeat('x', 101);
        $rows[2]['phone'] = str_repeat('1', 51);
        $rows[3]['mobile'] = str_repeat('1', 51);
        $rows[4]['email'] = str_repeat('e', 250).'@example.test';
        $rows[5]['first_name'] = str_repeat('T', 121); // a group user, left out: its length does not matter

        return $rows;
    }]);

    expect($report->problems())->toBe([
        'people.csv user 1 has a first name longer than 100 characters.',
        'people.csv user 2 has a last name longer than 100 characters.',
        'people.csv user 3 has a phone number longer than 50 characters.',
        'people.csv user 4 has a mobile number longer than 50 characters.',
        'people.csv user 5 has an email longer than 255 characters.',
    ]);
});

it('takes values that just fit their columns', function () {
    $report = peopleCheck(['people' => function (array $rows) {
        $rows[0]['first_name'] = str_repeat('é', 100);
        $rows[2]['phone'] = str_repeat('1', 50);

        return $rows;
    }]);

    expect($report->problems())->toBe([]);
});

it('needs the columns of people.csv', function () {
    $folder = OldBmsFixture::folder();
    file_put_contents("$folder/people.csv", "id,login,first_name\n1,anna,Anna\n");
    $report = new ImportReport;
    (new PeopleImporter)->check(new OldBmsData($folder), $report);

    expect($report->problems())->toContain('people has no column email.');
});

it('gives nobody a log-in or invited_at here', function () {
    [$run] = peopleWrite();

    foreach ([1, 2, 3, 4, 5, 7] as $id) {
        $contact = $run->find('user', $id)->fresh();
        expect($contact->login->value)->toBe('none')
            ->and($contact->invited_at)->toBeNull()
            ->and($contact->password)->toBeNull();
    }
});

it('leaves an existing contact with a group user\'s email alone', function () {
    $person = Contact::factory()->systemAdmin()->create(['first_name' => 'Tru', 'email' => 'trust@example.test']);
    [$run] = peopleWrite();

    expect($run->find('user', 6))->toBeNull()
        ->and($person->fresh()->first_name)->toBe('Tru')
        ->and($person->fresh()->last_name)->not->toBe('Example Residents Trust');
});

it('shows the group-user warning on the check and counts reused contacts', function () {
    expect(collect(peopleCheck()->warnings())->contains(fn ($w) => str_contains($w, 'trust')))->toBeTrue();
    Contact::factory()->create(['email' => 'ben.made@example.test']);
    [, $report] = peopleWrite();
    expect($report->counts()['contacts reused'])->toBe(1)->and($report->counts()['contacts'])->toBe(5);
});
