<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Person;

uses(RefreshDatabase::class);

function csvRows(string $content): array
{
    expect(str_starts_with($content, "\u{FEFF}"))->toBeTrue();
    $content = substr($content, strlen("\u{FEFF}"));
    $lines = array_filter(preg_split('/\r?\n/', $content));

    return array_map('str_getcsv', array_values($lines));
}

function resident(Household $household, string $last, array $person = [], array $occupancy = []): Occupancy
{
    $p = Person::factory()->create(array_merge(['first_name' => 'Made-up', 'last_name' => $last], $person));

    return Occupancy::factory()->create(array_merge(['person_id' => $p->id, 'household_id' => $household->id, 'moved_in' => '2020-01-01'], $occupancy));
}

it('downloads current residents only, with the header row', function () {
    $user = Contact::factory()->level(AccessLevel::Secretary)->create();
    $household = Household::factory()->create(['label' => 'The Made-ups']);
    resident($household, 'Stays', ['email' => 'stays@example.test', 'phone' => '0400 111 222', 'postal_address' => '1 Example Rd']);
    resident($household, 'Gone', [], ['moved_out' => '2026-01-01']);

    $response = $this->actingAs($user)->get('/register/residents.csv')->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('text/csv');
    expect($response->headers->get('Content-Disposition'))->toContain('attachment')->toContain('residents-'.now()->timezone('Australia/Sydney')->toDateString().'.csv');

    $rows = csvRows($response->streamedContent());
    expect($rows[0])->toBe(['lot_no', 'street_no', 'household', 'first_name', 'last_name', 'role', 'moved_in', 'email', 'phone', 'postal_address'])
        ->and($rows)->toHaveCount(2)
        ->and($rows[1][2])->toBe('The Made-ups')
        ->and($rows[1][4])->toBe('Stays')
        ->and($rows[1][5])->toBe('owner')
        ->and($rows[1][6])->toBe('2020-01-01')
        ->and($rows[1][7])->toBe('stays@example.test');
});

it('writes one export audit entry with the row count', function () {
    $user = Contact::factory()->level(AccessLevel::Bookkeeper)->create();
    $household = Household::factory()->create();
    resident($household, 'A');
    resident($household, 'B');

    $this->actingAs($user)->get('/register/residents.csv')->streamedContent();

    $entry = AuditEntry::query()->where('action', 'export')->sole();
    expect($entry->module)->toBe('register')->and($entry->summary)->toContain('2');
});

it('guards against spreadsheet formulas', function () {
    $user = Contact::factory()->level(AccessLevel::Treasurer)->create();
    $household = Household::factory()->create();
    resident($household, '=cmd()', ['first_name' => '+1', 'email' => '@x', 'phone' => '-5', 'postal_address' => 'Plain, with "quotes"']);

    $rows = csvRows($this->actingAs($user)->get('/register/residents.csv')->streamedContent());

    expect($rows[1][3])->toBe("'+1")->and($rows[1][4])->toBe("'=cmd()")->and($rows[1][7])->toBe("'@x")
        ->and($rows[1][8])->toBe("'-5")->and($rows[1][9])->toBe('Plain, with "quotes"');
});

it('lets the auditor download and keeps neighbours and the convenor out', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Auditor)->create())->get('/register/residents.csv')->assertOk();
    foreach ([AccessLevel::Neighbour, AccessLevel::Convenor] as $level) {
        $this->actingAs(Contact::factory()->level($level)->create())->get('/register/residents.csv')->assertForbidden();
    }
    expect(AuditEntry::query()->where('action', 'export')->count())->toBe(1);
});

it('starts the file with a UTF-8 byte-order mark, once', function () {
    $user = Contact::factory()->level(AccessLevel::Secretary)->create();
    resident(Household::factory()->create(), 'Zoë');

    $content = $this->actingAs($user)->get('/register/residents.csv')->streamedContent();

    expect(substr($content, 0, 3))->toBe("\xEF\xBB\xBF")
        ->and(substr_count($content, "\u{FEFF}"))->toBe(1)
        ->and($content)->toContain('Zoë');
});

it('also guards cells that start with a tab or a carriage return', function () {
    $user = Contact::factory()->level(AccessLevel::Treasurer)->create();
    resident(Household::factory()->create(), "\t=1+1", ['first_name' => "\r=2+2", 'phone' => "\t0400"]);

    $content = $this->actingAs($user)->get('/register/residents.csv')->streamedContent();

    expect($content)->toContain("\"'\t=1+1\"")
        ->and($content)->toContain("\"'\r=2+2\"")
        ->and($content)->toContain("\"'\t0400\"");
});
